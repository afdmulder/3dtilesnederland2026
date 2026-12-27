<?php
declare(strict_types=1);

require_once __DIR__.'/BillingSubscriptionProjection.php';
require_once __DIR__.'/AuditLog.php';
require_once __DIR__.'/TestAccountRuntime.php';

/**
 * LOCAL CLI/HTTP or protected TEST HTTP/worker. Call only with an authorized account UUID
 * and a trusted server-side billing fetcher, never a request-supplied snapshot.
 */
final class BillingSubscriptionReconciler
{
    /**
     * Serialize central fetch and local apply per account. The callable receives
     * account UUID and returns BillingClient::getSubscriptions() response.
     */
    public static function refresh(PDO $pdo, string $accountUuid, callable $fetch): array
    {
        $env = getenv('APP_ENV');
        if (!TestAccountRuntime::billingReconciliationAllowed($env, PHP_SAPI,
                defined('TILES_TEST_ENTRYPOINT') && TILES_TEST_ENTRYPOINT === true,
                getenv('TEST_ACCOUNT_ENABLED'), (string)($_SERVER['HTTP_HOST'] ?? ''),
                getenv('BILLING_ENABLED'), getenv('BILLING_API_URL'), getenv('BILLING_CLIENT_ID'),
                getenv('BILLING_CLIENT_SECRET'), getenv('BILLING_CALLBACK_ENABLED'),
                defined('TILES_TEST_BILLING_WORKER') && TILES_TEST_BILLING_WORKER === true,
                getenv('BILLING_CALLBACK_SECRET'))
            || $pdo->query('SELECT DATABASE()')->fetchColumn() !== TestAccountRuntime::billingDatabase($env)) {
            throw new LogicException('Protected billing reconciliation required');
        }
        if ($pdo->inTransaction()) throw new LogicException('Independent connection transaction required');
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $accountUuid)) {
            throw new InvalidArgumentException('Invalid account UUID');
        }

        $name = '3dt:billing:'.hash('sha256', $env.':'.$accountUuid);
        $name = substr($name, 0, 64);
        $owned = self::query($pdo, 'SELECT IS_USED_LOCK(?) = CONNECTION_ID()', [$name])->fetchColumn();
        if ((int)$owned === 1) throw new LogicException('Recursive billing refresh');
        if ((int)self::query($pdo, 'SELECT GET_LOCK(?, 5)', [$name])->fetchColumn() !== 1) {
            throw new RuntimeException('Billing account busy', 409);
        }
        try {
            // Validate existence before making any external request.
            $account = self::query($pdo,
                'SELECT id,uuid,account_type FROM accounts WHERE uuid=?', [$accountUuid])->fetch(PDO::FETCH_ASSOC);
            if (!$account || $account['uuid'] !== $accountUuid || $account['account_type'] !== 'personal') {
                throw new DomainException('Personal billing account not found');
            }
            $accountId = (int)$account['id'];
            // No SQL transaction is held during the remote call.
            $response = $fetch($accountUuid);
            if (!is_array($response)) throw new DomainException('Invalid billing response');

            $pdo->beginTransaction();
            try {
                $result = self::apply($pdo, $accountId, $accountUuid, $response);
                $pdo->commit();
                return $result;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        } finally {
            self::query($pdo, 'SELECT RELEASE_LOCK(?)', [$name])->closeCursor();
        }
    }

    private static function apply(PDO $pdo, int $accountId, string $uuid, array $response): array
    {
        // Match the existing lock order: personal owner, account, subscription, keys.
        $owners = self::query($pdo,
            "SELECT user_id FROM account_members WHERE account_id=? AND role='owner'",
            [$accountId])->fetchAll(PDO::FETCH_COLUMN);
        if (count($owners)!==1) throw new DomainException('Personal account owner ambiguous');
        $ownerId = (int)$owners[0];
        if (!self::query($pdo, 'SELECT id FROM users WHERE id=? FOR UPDATE', [$ownerId])->fetchColumn()) {
            throw new DomainException('Personal account owner missing');
        }
        // Do not require active/verified owner here: a suspended owner still needs
        // subscription changes recorded and keys revoked by existing authorization.
        $account = self::query($pdo, 'SELECT uuid,account_type FROM accounts WHERE id=? FOR UPDATE',
            [$accountId])->fetch(PDO::FETCH_ASSOC);
        $lockedOwners = self::query($pdo,
            "SELECT user_id FROM account_members WHERE account_id=? AND role='owner' FOR UPDATE",
            [$accountId])->fetchAll(PDO::FETCH_COLUMN);
        if (!$account || $account['uuid']!==$uuid || $account['account_type']!=='personal'
            || count($lockedOwners)!==1 || (int)$lockedOwners[0]!==$ownerId) {
            throw new DomainException('Personal account changed during refresh');
        }
        $old = self::query($pdo, 'SELECT * FROM account_subscriptions WHERE account_id=? FOR UPDATE',
            [$accountId])->fetch(PDO::FETCH_ASSOC);
        if (!$old) throw new DomainException('Local subscription missing');

        // Verify identity before any fail-closed change, even for malformed snapshots.
        $customer = $response['stripe_customer_id'] ?? null;
        $snapshots = $response['subscriptions'] ?? null;
        if (!is_string($customer) || !preg_match('/^cus_[A-Za-z0-9_]+$/D', $customer)
            || strlen($customer)>255 || !is_array($snapshots) || !array_is_list($snapshots)
            || ($old['stripe_customer_id'] !== null && $customer !== $old['stripe_customer_id'])) {
            throw new DomainException('Billing customer identity mismatch');
        }
        foreach ($snapshots as $snapshot) {
            if (!is_array($snapshot) || ($snapshot['external_user_id'] ?? null) !== $uuid) {
                throw new DomainException('Billing account identity mismatch');
            }
        }

        $quarantined = false;
        try {
            $desired = BillingSubscriptionProjection::project($uuid, $response,
                $old['stripe_customer_id'], $old['stripe_subscription_id']);
            $plan = self::query($pdo,
                'SELECT id,active,api_access_enabled FROM subscription_plans WHERE code=? LOCK IN SHARE MODE',
                [$desired['plan_code']])->fetch(PDO::FETCH_ASSOC);
            if (!$plan || (int)$plan['active'] !== 1
                || (int)$plan['api_access_enabled'] !== (int)($desired['plan_code']==='DATA')) {
                throw new DomainException('Local billing plan misconfigured');
            }
            $next = [
                'subscription_plan_id'=>(int)$plan['id'],
                'stripe_customer_id'=>$desired['stripe_customer_id'],
                'stripe_subscription_id'=>$desired['stripe_subscription_id'],
                'status'=>$desired['status'],
                'current_period_start'=>$desired['current_period_start'],
                'current_period_end'=>$desired['current_period_end'],
                'cancel_at_period_end'=>(int)$desired['cancel_at_period_end'],
                'cancelled_at'=>$desired['status']==='cancelled' ? $old['cancelled_at'] : null
            ];
        } catch (DomainException $e) {
            // Do not bind a new or unverified billing customer from bad data.
            if ($old['stripe_customer_id'] === null) throw $e;
            // Known customer and verified local ownership: deny access without
            // replacing identities, status, plan or other account metadata.
            $quarantined = true;
            $next = self::normalize($old);
            $next['current_period_start'] = null;
            $next['current_period_end'] = null;
        }
        $previous = self::normalize($old);
        if ($next === $previous) {
            return ['changed'=>false,'quarantined'=>$quarantined,'queued'=>0];
        }

        // Unique Stripe identifiers are enforced by the existing DB constraints.
        // On collision all changes below roll back. Never move a subscription.
        self::query($pdo,
            'UPDATE account_subscriptions SET subscription_plan_id=?,stripe_customer_id=?,
             stripe_subscription_id=?,status=?,current_period_start=?,current_period_end=?,
             cancel_at_period_end=?,cancelled_at=? WHERE account_id=?',
            [...array_values($next),$accountId]);

        $keys = self::query($pdo, 'SELECT id,sync_version FROM api_keys WHERE account_id=? ORDER BY id FOR UPDATE',
            [$accountId])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($keys as $key) {
            $version = (int)$key['sync_version'];
            if ($version < 1 || $version >= PHP_INT_MAX) throw new RuntimeException('Invalid key sync version');
            $version++;
            self::query($pdo, 'UPDATE api_keys SET sync_version=? WHERE id=?', [$version,$key['id']]);
            self::query($pdo, "INSERT INTO api_key_sync_queue(api_key_id,sync_version,status) VALUES (?,?,'pending')",
                [$key['id'],$version]);
        }
        AuditLog::write(
            eventType: $quarantined ? 'billing.subscription.quarantined' : 'billing.subscription.reconciled',
            entityType: 'account', entityUuid: $uuid,
            metadata: ['old_status'=>$previous['status'],'new_status'=>$next['status'],'queued'=>count($keys)],
            pdo: $pdo
        );
        return ['changed'=>true,'quarantined'=>$quarantined,'queued'=>count($keys)];
    }

    private static function normalize(array $row): array
    {
        return [
            'subscription_plan_id'=>(int)$row['subscription_plan_id'],
            'stripe_customer_id'=>$row['stripe_customer_id'],
            'stripe_subscription_id'=>$row['stripe_subscription_id'],
            'status'=>$row['status'],
            'current_period_start'=>$row['current_period_start'],
            'current_period_end'=>$row['current_period_end'],
            'cancel_at_period_end'=>(int)$row['cancel_at_period_end'],
            'cancelled_at'=>$row['cancelled_at']
        ];
    }

    private static function query(PDO $pdo, string $sql, array $args = []): PDOStatement
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }
}
