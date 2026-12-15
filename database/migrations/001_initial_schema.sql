-- ==================================================
-- 3DTilesNederland
-- Migration: 001_initial_schema.sql
--
-- Initial database schema:
-- - Seed administration
-- - User management
-- - Authentication
-- - Audit logging
-- - Account management
--
-- The schema_migrations table is managed by migrate.php.
-- ==================================================


-- ==================================================
-- Seed administration
-- ==================================================

CREATE TABLE schema_seeds (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    filename VARCHAR(255) NOT NULL,
    checksum CHAR(64) NOT NULL,

    applied_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_schema_seeds_filename (filename)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ==================================================
-- Users
-- ==================================================

CREATE TABLE users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid CHAR(36) NOT NULL,
    email VARCHAR(255) NOT NULL,

    preferences JSON NULL,
    password_hash VARCHAR(255) NULL,
    display_name VARCHAR(150) NULL,

    status ENUM(
        'pending',
        'active',
        'suspended',
        'deleted'
    ) NOT NULL DEFAULT 'pending',

    email_verified_at DATETIME NULL,

    login_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_login_at DATETIME NULL,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_users_uuid (uuid),
    UNIQUE KEY uq_users_email (email),

    KEY idx_users_status (status)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ==================================================
-- User identities
-- ==================================================

CREATE TABLE user_identities (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,

    provider ENUM(
        'local',
        'google',
        'oup'
    ) NOT NULL,

    provider_user_id VARCHAR(255) NOT NULL,
    email VARCHAR(255) NULL,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_user_identities_provider (
        provider,
        provider_user_id
    ),

    KEY idx_user_identities_user (user_id),
    KEY idx_user_identities_email (email),

    CONSTRAINT fk_user_identities_user
        FOREIGN KEY (user_id)
        REFERENCES users (id)
        ON DELETE CASCADE

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ==================================================
-- Authentication tokens
-- ==================================================

CREATE TABLE auth_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,

    token_hash CHAR(64) NOT NULL,

    token_type ENUM(
        'email_verification',
        'password_reset'
    ) NOT NULL,

    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_auth_tokens_hash (token_hash),

    KEY idx_auth_tokens_user_type (
        user_id,
        token_type
    ),

    KEY idx_auth_tokens_expires (expires_at),

    CONSTRAINT fk_auth_tokens_user
        FOREIGN KEY (user_id)
        REFERENCES users (id)
        ON DELETE CASCADE

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ==================================================
-- Audit log
-- ==================================================

CREATE TABLE audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NULL,

    event_type VARCHAR(100) NOT NULL,
    entity_type VARCHAR(100) NULL,
    entity_uuid CHAR(36) NULL,

    ip_address VARCHAR(45) NULL,
    user_agent VARCHAR(500) NULL,

    metadata JSON NULL,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    KEY idx_audit_user_created (
        user_id,
        created_at
    ),

    KEY idx_audit_event_created (
        event_type,
        created_at
    ),

    KEY idx_audit_event_ip_created (
        event_type,
        ip_address,
        created_at
    ),

    CONSTRAINT fk_audit_log_user
        FOREIGN KEY (user_id)
        REFERENCES users (id)
        ON DELETE SET NULL

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ==================================================
-- Accounts
-- ==================================================

CREATE TABLE accounts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid CHAR(36) NOT NULL,

    name VARCHAR(150) NOT NULL,

    account_type ENUM(
        'personal',
        'organization'
    ) NOT NULL DEFAULT 'personal',

    status ENUM(
        'active',
        'suspended',
        'deleted'
    ) NOT NULL DEFAULT 'active',

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_accounts_uuid (uuid),

    KEY idx_accounts_status (status),
    KEY idx_accounts_type (account_type)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ==================================================
-- Account members
-- ==================================================

CREATE TABLE account_members (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    account_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,

    role ENUM(
        'owner',
        'editor',
        'viewer'
    ) NOT NULL DEFAULT 'viewer',

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_account_members_account_user (
        account_id,
        user_id
    ),

    KEY idx_account_members_user (user_id),

    KEY idx_account_members_account_role (
        account_id,
        role
    ),

    CONSTRAINT fk_account_members_account
        FOREIGN KEY (account_id)
        REFERENCES accounts (id)
        ON DELETE CASCADE,

    CONSTRAINT fk_account_members_user
        FOREIGN KEY (user_id)
        REFERENCES users (id)
        ON DELETE RESTRICT

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;