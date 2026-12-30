<?php
declare(strict_types=1);

final class BillingAccountView
{
    /** No Stripe identifiers, credentials or other account data leave the API. */
    public static function build(array $subscription, bool $hasCustomer, bool $configured, bool $dataAvailable, int $price, string $currency): array
    {
        $plan = $subscription['plan_code'];
        $status = $subscription['subscription_status'];
        $canCheckout = $configured && $dataAvailable && $plan === 'FREE' && $subscription['plan_active'] && $subscription['account_status'] === 'active'
            && in_array($status, ['free','cancelled'], true);
        $access = $plan === 'DATA' && $subscription['account_status'] === 'active'
            && $subscription['plan_active'] && $subscription['api_access_enabled']
            && $subscription['period_valid'] && in_array($status, ['active','trialing','past_due'], true);
        return [
            'plan'=>$plan,
            'status'=>$status,
            'period_start_utc'=>$subscription['current_period_start'],
            'period_end_utc'=>$subscription['current_period_end'],
            'cancel_at_period_end'=>$subscription['cancel_at_period_end'],
            'api_access'=>$access,
            'max_api_keys'=>$access ? $subscription['max_api_keys'] : 0,
            'max_origins_per_key'=>$access ? $subscription['max_origins_per_key'] : 0,
            'price_monthly_cents'=>$price,
            'currency'=>$currency,
            'billing_available'=>$configured,
            'can_checkout'=>$canCheckout,
            'can_portal'=>$configured && $hasCustomer
        ];
    }
}
