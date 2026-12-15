-- ==================================================
-- 3DTilesNederland
-- Migration: 004_api_keys.sql
--
-- API key management, allowed origins
-- and dataset access restrictions.
-- ==================================================


-- ==================================================
-- API keys
-- ==================================================

CREATE TABLE api_keys (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid CHAR(36) NOT NULL,

    account_id BIGINT UNSIGNED NOT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,

    name VARCHAR(150) NOT NULL,
    description VARCHAR(500) NULL,

    key_hash CHAR(64)
        CHARACTER SET ascii
        COLLATE ascii_bin
        NOT NULL,

    key_prefix VARCHAR(8)
        CHARACTER SET ascii
        COLLATE ascii_bin
        NOT NULL,

    status ENUM(
        'active',
        'inactive',
        'revoked'
    ) NOT NULL DEFAULT 'active',

    expires_at DATETIME NULL,
    revoked_at DATETIME NULL,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_api_keys_uuid (uuid),
    UNIQUE KEY uq_api_keys_hash (key_hash),

    KEY idx_api_keys_account_status (
        account_id,
        status
    ),

    KEY idx_api_keys_created_by (
        created_by_user_id
    ),

    KEY idx_api_keys_expires_at (
        expires_at
    ),

    CONSTRAINT fk_api_keys_account
        FOREIGN KEY (account_id)
        REFERENCES accounts (id)
        ON DELETE RESTRICT,

    CONSTRAINT fk_api_keys_created_by
        FOREIGN KEY (created_by_user_id)
        REFERENCES users (id)
        ON DELETE SET NULL

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ==================================================
-- Allowed API key origins
-- ==================================================

CREATE TABLE api_key_origins (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    api_key_id BIGINT UNSIGNED NOT NULL,

    origin VARCHAR(512)
        CHARACTER SET ascii
        COLLATE ascii_bin
        NOT NULL,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_api_key_origins (
        api_key_id,
        origin
    ),

    CONSTRAINT fk_api_key_origins_key
        FOREIGN KEY (api_key_id)
        REFERENCES api_keys (id)
        ON DELETE CASCADE

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ==================================================
-- Allowed API key datasets
-- ==================================================

CREATE TABLE api_key_datasets (
    api_key_id BIGINT UNSIGNED NOT NULL,
    dataset_id BIGINT UNSIGNED NOT NULL,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (
        api_key_id,
        dataset_id
    ),

    KEY idx_api_key_datasets_dataset (
        dataset_id
    ),

    CONSTRAINT fk_api_key_datasets_key
        FOREIGN KEY (api_key_id)
        REFERENCES api_keys (id)
        ON DELETE CASCADE,

    CONSTRAINT fk_api_key_datasets_dataset
        FOREIGN KEY (dataset_id)
        REFERENCES datasets (id)
        ON DELETE RESTRICT

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;