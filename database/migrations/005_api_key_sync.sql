-- ==================================================
-- 3DTilesNederland
-- Migration: 005_api_key_sync.sql
--
-- Reliable API key synchronization with Cloudflare KV
-- using the transactional outbox pattern.
-- ==================================================


-- ==================================================
-- API key synchronization tracking
-- ==================================================

ALTER TABLE api_keys

    ADD COLUMN sync_version BIGINT UNSIGNED
        NOT NULL DEFAULT 1,

    ADD COLUMN synced_version BIGINT UNSIGNED
        NOT NULL DEFAULT 0,

    ADD COLUMN last_synced_at DATETIME NULL;


-- ==================================================
-- API key synchronization queue
-- ==================================================

CREATE TABLE api_key_sync_queue (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    api_key_id BIGINT UNSIGNED NOT NULL,

    sync_version BIGINT UNSIGNED NOT NULL,

    status ENUM(
        'pending',
        'processing',
        'completed',
        'failed',
        'superseded'
    ) NOT NULL DEFAULT 'pending',

    attempts INT UNSIGNED NOT NULL
        DEFAULT 0,

    next_attempt_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    locked_at DATETIME NULL,

    locked_by VARCHAR(100) NULL,

    last_error TEXT NULL,

    completed_at DATETIME NULL,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_api_key_sync_version (
        api_key_id,
        sync_version
    ),

    KEY idx_api_key_sync_pending (
        status,
        next_attempt_at,
        id
    ),

    KEY idx_api_key_sync_locked (
        status,
        locked_at
    ),

    KEY idx_api_key_sync_completed (
        status,
        completed_at
    ),

    CONSTRAINT fk_api_key_sync_queue_key
        FOREIGN KEY (api_key_id)
        REFERENCES api_keys (id)
        ON DELETE RESTRICT

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;