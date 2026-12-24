-- Commercial launch price for DATA (EUR 7.95 monthly).
-- Existing plan entitlements, datasets and API key limits are unchanged.

UPDATE subscription_plans
SET price_monthly_cents = 795
WHERE code = 'DATA' AND currency = 'EUR';
