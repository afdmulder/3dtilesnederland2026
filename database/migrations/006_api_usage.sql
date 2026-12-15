-- ==================================================
-- 3DTilesNederland
-- Migration: 006_api_usage.sql
--
-- Aggregated API usage statistics
-- and analytics import administration.
-- ==================================================


-- ==================================================
-- Daily API usage statistics
-- ==================================================

CREATE TABLE api_usage_daily (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    usage_date DATE NOT NULL,

    account_id BIGINT UNSIGNED NOT NULL,
    api_key_id BIGINT UNSIGNED NOT NULL,
    dataset_id BIGINT UNSIGNED NOT NULL,

    request_count BIGINT UNSIGNED NOT NULL
        DEFAULT 0,

    successful_request_count BIGINT UNSIGNED NOT NULL
        DEFAULT 0,

    client_error_count BIGINT UNSIGNED NOT NULL
        DEFAULT 0,

    server_error_count BIGINT UNSIGNED NOT NULL
        DEFAULT 0,

    cache_hit_count BIGINT UNSIGNED NOT NULL
        DEFAULT 0,

    cache_miss_count BIGINT UNSIGNED NOT NULL
        DEFAULT 0,

    r2_read_count BIGINT UNSIGNED NOT NULL
        DEFAULT 0,

    bytes_served BIGINT UNSIGNED NOT NULL
        DEFAULT 0,

    is_estimated BOOLEAN NOT NULL
        DEFAULT TRUE,

    imported_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_api_usage_daily (
        usage_date,
        api_key_id,
        dataset_id
    ),

    KEY idx_api_usage_account_date (
        account_id,
        usage_date
    ),

    KEY idx_api_usage_key_date (
        api_key_id,
        usage_date
    ),

    KEY idx_api_usage_dataset_date (
        dataset_id,
        usage_date
    ),

    CONSTRAINT fk_api_usage_account
        FOREIGN KEY (account_id)
        REFERENCES accounts (id)
        ON DELETE RESTRICT,

    CONSTRAINT fk_api_usage_key
        FOREIGN KEY (api_key_id)
        REFERENCES api_keys (id)
        ON DELETE RESTRICT,

    CONSTRAINT fk_api_usage_dataset
        FOREIGN KEY (dataset_id)
        REFERENCES datasets (id)
        ON DELETE RESTRICT

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ==================================================
-- API usage import administration
-- ==================================================

CREATE TABLE api_usage_import_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    source VARCHAR(50) NOT NULL
        DEFAULT 'cloudflare_analytics_engine',

    period_start DATETIME NOT NULL,
    period_end DATETIME NOT NULL,

    status ENUM(
        'running',
        'completed',
        'failed'
    ) NOT NULL DEFAULT 'running',

    rows_imported BIGINT UNSIGNED NOT NULL
        DEFAULT 0,

    last_error TEXT NULL,

    started_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    completed_at DATETIME NULL,

    PRIMARY KEY (id),

    KEY idx_api_usage_import_status (
        status,
        started_at
    ),

    KEY idx_api_usage_import_period (
        period_start,
        period_end
    )

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ==================================================
-- Enforce consistent account ownership
-- ==================================================

ALTER TABLE api_keys

    ADD UNIQUE KEY uq_api_keys_account_id (
        account_id,
        id
    );


ALTER TABLE api_usage_daily

    ADD CONSTRAINT fk_api_usage_account_key
        FOREIGN KEY (account_id, api_key_id)
        REFERENCES api_keys (account_id, id)
        ON DELETE RESTRICT;