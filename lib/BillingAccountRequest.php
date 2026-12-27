<?php
declare(strict_types=1);

require_once __DIR__.'/ApiRequest.php';
require_once __DIR__.'/TestAccountRuntime.php';
require_once __DIR__.'/ApiResponse.php';
require_once __DIR__.'/AuthSession.php';
require_once __DIR__.'/AccountAuthorization.php';
require_once __DIR__.'/RateLimiter.php';
require_once __DIR__.'/SubscriptionService.php';
require_once __DIR__.'/BillingClient.php';
require_once __DIR__.'/BillingSubscriptionReconciler.php';
require_once __DIR__.'/BillingAccountView.php';
require_once __DIR__.'/ApiKeyWebRuntime.php';

final class BillingAccountRequest
{
    // This UI integration deliberately cannot create production payments.

    public static function initialize(): array
    {
        ApiRequest::requireMethod('GET','POST');
        if (!TestAccountRuntime::allowed()) {
            ApiResponse::error('BILLING_UNAVAILABLE','Protected billing environment required.',503);
        }
        $pdo = database_pdo();
        if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== TestAccountRuntime::billingDatabase(getenv('APP_ENV'))) {
            ApiResponse::error('BILLING_UNAVAILABLE','Billing environment database required.',503);
        }
        $user = AuthSession::current($pdo);
        if (!$user) {
            session_write_close();
            ApiResponse::error('UNAUTHENTICATED','Authentication required.',401);
        }
        $method = ApiRequest::method();
        if ($method === 'POST') CsrfProtection::requireValid();
        session_write_close();

        // No account ID is accepted from a browser. Resolve the personal owner.
        $stmt = $pdo->prepare("SELECT a.id FROM accounts a JOIN account_members m ON a.id=m.account_id
            WHERE m.user_id=? AND m.role='owner' AND a.account_type='personal'");
        $stmt->execute([(int)$user['id']]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids)!==1) throw new DomainException('Personal account unavailable');
        $account = AccountAuthorization::requireOwner($pdo,(int)$user['id'],(int)$ids[0],false,(string)$user['session_version']);
        $owners=$pdo->prepare("SELECT user_id FROM account_members WHERE account_id=? AND role='owner'");
        $owners->execute([$account['id']]);
        $ownerIds=$owners->fetchAll(PDO::FETCH_COLUMN);
        if (count($ownerIds)!==1 || (int)$ownerIds[0] !== (int)$user['id']) {
            throw new DomainException('Personal account owner ambiguous');
        }
        return [$pdo,$user,$account,$method];
    }

    public static function configured(): bool
    {
        return TestAccountRuntime::billingConfigured(getenv('APP_ENV'),getenv('BILLING_ENABLED'),
            getenv('BILLING_API_URL'),getenv('BILLING_CLIENT_ID'),getenv('BILLING_CLIENT_SECRET'),
            getenv('BILLING_CALLBACK_ENABLED'));
    }

    public static function client(): BillingClient
    {
        if (!self::configured()) throw new RuntimeException('Billing TEST configuration required',503);
        return new BillingClient();
    }

    public static function view(PDO $pdo, array $account): array
    {
        $s = SubscriptionService::getSubscription($pdo,$account['id']);
        if (!$s) throw new DomainException('Missing local subscription');
        $stmt=$pdo->prepare('SELECT stripe_customer_id FROM account_subscriptions WHERE account_id=?');
        $stmt->execute([$account['id']]);
        $hasCustomer = is_string($stmt->fetchColumn());
        $plan=$pdo->query("SELECT active,api_access_enabled,price_monthly_cents,currency FROM subscription_plans WHERE code='DATA'")->fetch(PDO::FETCH_ASSOC);
        $dataAvailable = $plan && (int)$plan['active']===1 && (int)$plan['api_access_enabled']===1
            && (int)$plan['price_monthly_cents'] > 0 && $plan['currency']==='EUR';
        $view = BillingAccountView::build($s,$hasCustomer,self::configured(),(bool)$dataAvailable,
            (int)($plan['price_monthly_cents']??0),(string)($plan['currency']??'EUR'));
        // Availability is separate from DATA entitlement. The endpoints
        // independently enforce the runtime, active session and account rights.
        $view['api_key_management_available'] = ApiKeyWebRuntime::allowed()
            && ApiKeyWebRuntime::databaseMatches(getenv('APP_ENV'),$pdo->query('SELECT DATABASE()')->fetchColumn());
        return $view;
    }

    public static function knownCustomer(PDO $pdo,int $accountId): bool
    {
        $stmt=$pdo->prepare('SELECT stripe_customer_id FROM account_subscriptions WHERE account_id=?');
        $stmt->execute([$accountId]);
        return is_string($stmt->fetchColumn());
    }

    public static function refresh(PDO $pdo,array $account,BillingClient $client): array
    {
        try {
            $r=BillingSubscriptionReconciler::refresh($pdo,$account['uuid'],[$client,'getSubscriptions']);
            return ['confirmed'=>true,'quarantined'=>$r['quarantined']];
        } catch (RuntimeException $e) {
            // An account not yet created in Billing TEST remains FREE. A known
            // customer missing centrally is an error, never a downgrade to FREE.
            if ($e->getCode()===404 && !self::knownCustomer($pdo,$account['id'])) {
                return ['confirmed'=>true,'quarantined'=>false];
            }
            throw $e;
        }
    }
}
