-- ==================================================
-- 3DTilesNederland
-- Migration: 008_admin_views.sql
--
-- Administrative reporting and system monitoring.
-- ==================================================


-- ==================================================
-- User overview
-- ==================================================

CREATE SQL SECURITY INVOKER VIEW admin_user_overview AS

SELECT
    u.id AS user_id,
    u.uuid,
    u.email,
    u.display_name,
    u.status,
    u.email_verified_at,
    u.login_count,
    u.last_login_at,

    (
        SELECT COUNT(*)
        FROM account_members am
        WHERE am.user_id = u.id
    ) AS account_count,

    (
        SELECT COUNT(*)
        FROM user_identities ui
        WHERE ui.user_id = u.id
    ) AS identity_count,

    u.created_at,
    u.updated_at

FROM users u;


-- ==================================================
-- Account overview
-- ==================================================

CREATE SQL SECURITY INVOKER VIEW admin_account_overview AS

SELECT
    a.id AS account_id,
    a.uuid,
    a.name AS account_name,
    a.account_type,
    a.status AS account_status,

    sp.code AS subscription_plan,
    s.status AS subscription_status,

    sp.price_monthly_cents,
    sp.currency,

    s.current_period_start,
    s.current_period_end,
    s.cancel_at_period_end,

    (
        SELECT COUNT(*)
        FROM account_members am
        WHERE am.account_id = a.id
    ) AS member_count,

    (
        SELECT COUNT(*)
        FROM api_keys k
        WHERE k.account_id = a.id
    ) AS api_key_count,

    (
        SELECT COUNT(*)
        FROM api_keys k
        WHERE k.account_id = a.id
          AND k.status = 'active'
          AND (
              k.expires_at IS NULL
              OR k.expires_at > UTC_TIMESTAMP()
          )
    ) AS active_api_key_count,

    a.created_at,
    a.updated_at

FROM accounts a

LEFT JOIN account_subscriptions s
    ON s.account_id = a.id

LEFT JOIN subscription_plans sp
    ON sp.id = s.subscription_plan_id;


-- ==================================================
-- Subscription overview
-- ==================================================

CREATE SQL SECURITY INVOKER VIEW admin_subscription_overview AS

SELECT
    sp.id AS subscription_plan_id,
    sp.code AS subscription_plan,
    sp.name,
    sp.currency,
    sp.price_monthly_cents,

    COUNT(s.id) AS subscription_count,

    SUM(
        CASE WHEN s.status = 'free'
        THEN 1 ELSE 0 END
    ) AS free_count,

    SUM(
        CASE WHEN s.status = 'active'
        THEN 1 ELSE 0 END
    ) AS active_count,

    SUM(
        CASE WHEN s.status = 'trialing'
        THEN 1 ELSE 0 END
    ) AS trialing_count,

    SUM(
        CASE WHEN s.status = 'past_due'
        THEN 1 ELSE 0 END
    ) AS past_due_count,

    SUM(
        CASE WHEN s.status = 'cancelled'
        THEN 1 ELSE 0 END
    ) AS cancelled_count,

    SUM(
        CASE WHEN s.cancel_at_period_end = TRUE
        THEN 1 ELSE 0 END
    ) AS pending_cancellation_count,

    SUM(
        CASE WHEN s.status = 'active'
        THEN sp.price_monthly_cents
        ELSE 0 END
    ) AS estimated_mrr_cents,

    sp.active

FROM subscription_plans sp

LEFT JOIN account_subscriptions s
    ON s.subscription_plan_id = sp.id

GROUP BY
    sp.id,
    sp.code,
    sp.name,
    sp.currency,
    sp.price_monthly_cents,
    sp.active;


-- ==================================================
-- Dataset overview
-- ==================================================

CREATE SQL SECURITY INVOKER VIEW admin_dataset_overview AS

SELECT
    d.id AS dataset_id,
    d.uuid,
    d.code AS dataset_code,
    d.name,
    d.status AS dataset_status,

    v.version AS current_version,
    v.status AS current_version_status,
    v.storage_prefix,
    v.entrypoint,
    v.tileset_spec_version,

    v.size_bytes AS current_size_bytes,

    ROUND(
        v.size_bytes / 1073741824,
        2
    ) AS current_size_gib,

    v.object_count AS current_object_count,
    v.published_at,

    (
        SELECT COUNT(*)
        FROM dataset_versions dv
        WHERE dv.dataset_id = d.id
    ) AS version_count,

    (
        SELECT SUM(dv.size_bytes)
        FROM dataset_versions dv
        WHERE dv.dataset_id = d.id
    ) AS total_registered_size_bytes,

    (
        SELECT COUNT(*)
        FROM subscription_plan_datasets spd
        WHERE spd.dataset_id = d.id
    ) AS subscription_plan_count,

    d.created_at,
    d.updated_at

FROM datasets d

LEFT JOIN dataset_versions v
    ON v.id = d.current_version_id
   AND v.dataset_id = d.id;


-- ==================================================
-- API key overview
-- ==================================================

CREATE SQL SECURITY INVOKER VIEW admin_api_key_overview AS

SELECT
    k.id AS api_key_id,
    k.uuid,

    k.account_id,
    a.name AS account_name,
    a.status AS account_status,

    k.name AS api_key_name,
    k.key_prefix,
    k.status AS api_key_status,

    k.expires_at,
    k.revoked_at,

    (
        SELECT COUNT(*)
        FROM api_key_origins o
        WHERE o.api_key_id = k.id
    ) AS origin_count,

    (
        SELECT COUNT(*)
        FROM api_key_datasets kd
        WHERE kd.api_key_id = k.id
    ) AS dataset_count,

    k.sync_version,
    k.synced_version,
    k.last_synced_at,

    CASE
        WHEN k.sync_version = k.synced_version
            THEN 'synced'
        ELSE 'pending'
    END AS sync_status,

    CASE
        WHEN k.expires_at IS NOT NULL
         AND k.expires_at <= UTC_TIMESTAMP()
            THEN TRUE
        ELSE FALSE
    END AS is_expired,

    k.created_at,
    k.updated_at

FROM api_keys k

INNER JOIN accounts a
    ON a.id = k.account_id;


-- ==================================================
-- Monthly API usage per account
-- ==================================================

CREATE SQL SECURITY INVOKER VIEW admin_api_usage_monthly AS

SELECT
    DATE_FORMAT(
        u.usage_date,
        '%Y-%m'
    ) AS usage_month,

    u.account_id,
    a.name AS account_name,

    COUNT(DISTINCT u.api_key_id) AS api_key_count,
    COUNT(DISTINCT u.dataset_id) AS dataset_count,

    SUM(u.request_count) AS request_count,

    SUM(u.successful_request_count)
        AS successful_request_count,

    SUM(u.client_error_count)
        AS client_error_count,

    SUM(u.server_error_count)
        AS server_error_count,

    SUM(u.cache_hit_count)
        AS cache_hit_count,

    SUM(u.cache_miss_count)
        AS cache_miss_count,

    SUM(u.r2_read_count)
        AS r2_read_count,

    SUM(u.bytes_served)
        AS bytes_served,

    ROUND(
        SUM(u.bytes_served) / 1073741824,
        2
    ) AS gib_served,

    ROUND(
        100.0 * SUM(u.cache_hit_count) /
        NULLIF(
            SUM(u.cache_hit_count)
            + SUM(u.cache_miss_count),
            0
        ),
        2
    ) AS cache_hit_percentage,

    ROUND(
        100.0 * SUM(u.successful_request_count) /
        NULLIF(SUM(u.request_count), 0),
        2
    ) AS success_percentage,

    MAX(u.is_estimated) AS is_estimated,

    MAX(u.imported_at) AS last_imported_at

FROM api_usage_daily u

INNER JOIN accounts a
    ON a.id = u.account_id

GROUP BY
    DATE_FORMAT(u.usage_date, '%Y-%m'),
    u.account_id,
    a.name;


-- ==================================================
-- System health overview
-- ==================================================

CREATE SQL SECURITY INVOKER VIEW admin_system_health AS

SELECT
    'api_keys_unsynced' AS metric,
    COUNT(*) AS metric_value
FROM api_keys
WHERE sync_version <> synced_version

UNION ALL

SELECT
    'api_key_sync_pending',
    COUNT(*)
FROM api_key_sync_queue
WHERE status = 'pending'

UNION ALL

SELECT
    'api_key_sync_processing',
    COUNT(*)
FROM api_key_sync_queue
WHERE status = 'processing'

UNION ALL

SELECT
    'api_key_sync_failed',
    COUNT(*)
FROM api_key_sync_queue
WHERE status = 'failed'

UNION ALL

SELECT
    'stripe_webhooks_pending',
    COUNT(*)
FROM stripe_webhook_events
WHERE status = 'pending'

UNION ALL

SELECT
    'stripe_webhooks_processing',
    COUNT(*)
FROM stripe_webhook_events
WHERE status = 'processing'

UNION ALL

SELECT
    'stripe_webhooks_failed',
    COUNT(*)
FROM stripe_webhook_events
WHERE status = 'failed'

UNION ALL

SELECT
    'api_usage_imports_failed',
    COUNT(*)
FROM api_usage_import_runs
WHERE status = 'failed'

UNION ALL

SELECT
    'migrations_unresolved',
    COUNT(*)
FROM schema_migrations
WHERE status <> 'applied'

UNION ALL

SELECT
    'active_datasets_without_publication',
    COUNT(*)
FROM datasets d
LEFT JOIN dataset_versions v
    ON v.id = d.current_version_id
   AND v.dataset_id = d.id
WHERE d.status = 'active'
  AND (
      v.id IS NULL
      OR v.status <> 'published'
  );