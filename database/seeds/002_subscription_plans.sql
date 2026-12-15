-- ==================================================
-- 3DTilesNederland
-- Seed: 002_subscription_plans.sql
--
-- Initial subscription plans.
-- ==================================================


INSERT INTO subscription_plans (
    code,
    name,
    description,
    price_monthly_cents,
    currency,
    api_access_enabled,
    max_api_keys,
    max_origins_per_key,
    active,
    sort_order
)
VALUES
(
    'FREE',

    JSON_OBJECT(
        'nl', 'Gratis',
        'en', 'Free'
    ),

    JSON_OBJECT(
        'nl', 'Gratis toegang tot het klantenportaal en de datasetcatalogus.',
        'en', 'Free access to the customer portal and dataset catalog.'
    ),

    0,
    'EUR',
    FALSE,
    0,
    0,
    TRUE,
    10
),
(
    'DATA',

    JSON_OBJECT(
        'nl', 'Data',
        'en', 'Data'
    ),

    JSON_OBJECT(
        'nl', 'API-toegang tot alle vier landelijke 3D-datasets.',
        'en', 'API access to all four nationwide 3D datasets.'
    ),

    500,
    'EUR',
    TRUE,
    5,
    10,
    TRUE,
    20
);