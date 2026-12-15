-- ==================================================
-- 3DTilesNederland
-- Seed: 003_subscription_plan_datasets.sql
--
-- Initial dataset entitlements for subscription plans.
-- ==================================================


INSERT INTO subscription_plan_datasets (
    subscription_plan_id,
    dataset_id
)
SELECT
    sp.id,
    d.id

FROM subscription_plans sp

CROSS JOIN datasets d

WHERE sp.code = 'DATA'

  AND d.code IN (
      'buildings_nl',
      'trees_nl',
      'streetlights_nl',
      'forests_nl'
  );