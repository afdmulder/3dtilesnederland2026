<?php
declare(strict_types=1);

/**
 * Pure projection of the complete central subscription response.
 * No database writes, external requests or access grants.
 */
final class BillingSubscriptionProjection
{
    private const TERMINAL = ['canceled', 'incomplete_expired'];
    private const CURRENT = ['active', 'trialing', 'incomplete', 'past_due', 'unpaid', 'paused'];
    private const MAX_TIMESTAMP = 253402300799;

    public static function project(
        string $accountUuid,
        array $response,
        ?string $knownCustomerId = null,
        ?string $knownSubscriptionId = null
    ): array {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $accountUuid)) {
            throw new InvalidArgumentException('Invalid account UUID');
        }
        $customer = $response['stripe_customer_id'] ?? null;
        $snapshots = $response['subscriptions'] ?? null;
        if (!self::stripeId($customer, 'cus_') || !is_array($snapshots) || !array_is_list($snapshots)
            || ($knownCustomerId !== null && $customer !== $knownCustomerId)) {
            throw new DomainException('Invalid billing customer response');
        }

        $current = [];
        $terminal = [];
        $seen = [];
        foreach ($snapshots as $snapshot) {
            if (!is_array($snapshot) || ($snapshot['external_user_id'] ?? null) !== $accountUuid) {
                throw new DomainException('Billing account mismatch');
            }
            $id = $snapshot['subscription_id'] ?? null;
            $status = $snapshot['status'] ?? null;
            if (!self::stripeId($id, 'sub_') || isset($seen[$id])) {
                throw new DomainException('Invalid or duplicate subscription ID');
            }
            $seen[$id] = true;
            if (in_array($status, self::TERMINAL, true)) {
                $terminal[$id] = $snapshot;
            } elseif (in_array($status, self::CURRENT, true)) {
                $current[] = $snapshot;
            } else {
                throw new DomainException('Unsupported billing subscription status');
            }
        }

        if (count($current) > 1) {
            throw new DomainException('Multiple current billing subscriptions');
        }
        // Never silently erase a known subscription missing from the central view.
        if ($knownSubscriptionId !== null && !isset($seen[$knownSubscriptionId])) {
            throw new DomainException('Known billing subscription missing');
        }

        if ($current === []) {
            // Terminal history cannot grant access. Preserve the previously linked
            // subscription ID if it is now terminal; otherwise no current ID.
            $id = $knownSubscriptionId;
            return [
                'plan_code'=>'FREE',
                'stripe_customer_id'=>$customer,
                'stripe_subscription_id'=>$id,
                'status'=>$terminal === [] ? 'free' : 'cancelled',
                'current_period_start'=>null,
                'current_period_end'=>null,
                'cancel_at_period_end'=>false
            ];
        }

        $snapshot = $current[0];
        $items = $snapshot['items'] ?? null;
        // A current but unrecognized product cannot create DATA entitlements.
        if (!is_array($items) || !array_is_list($items) || count($items) !== 1
            || !is_array($items[0]) || ($items[0]['product'] ?? null) !== 'standard'
            || ($items[0]['quantity'] ?? null) !== 1) {
            throw new DomainException('Unexpected billing product or quantity');
        }

        $start = $snapshot['current_period_start'] ?? null;
        $end = $snapshot['current_period_end'] ?? null;
        $cancelAt = $snapshot['cancel_at'] ?? null;
        $cancelAtPeriodEnd = $snapshot['cancel_at_period_end'] ?? null;
        // Missing/invalid cancellation or period data gives no usable period.
        $valid = self::timestamp($start) && self::timestamp($end) && $end > $start
            && is_bool($cancelAtPeriodEnd)
            && array_key_exists('cancel_at', $snapshot)
            && ($cancelAt === null || self::timestamp($cancelAt));
        if ($valid && $cancelAt !== null) {
            $end = min($end, $cancelAt);
            $valid = $end > $start;
        }

        return [
            'plan_code'=>'DATA',
            'stripe_customer_id'=>$customer,
            'stripe_subscription_id'=>$snapshot['subscription_id'],
            'status'=>$snapshot['status'],
            'current_period_start'=>$valid ? gmdate('Y-m-d H:i:s', $start) : null,
            'current_period_end'=>$valid ? gmdate('Y-m-d H:i:s', $end) : null,
            'cancel_at_period_end'=>$cancelAtPeriodEnd === true || self::timestamp($cancelAt)
        ];
    }

    private static function timestamp(mixed $value): bool
    {
        return is_int($value) && $value > 0 && $value <= self::MAX_TIMESTAMP;
    }

    private static function stripeId(mixed $value, string $prefix): bool
    {
        return is_string($value) && strlen($value) <= 255
            && preg_match('/^'.preg_quote($prefix, '/').'[A-Za-z0-9_]+$/D', $value) === 1;
    }
}
