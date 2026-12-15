-- ==================================================
-- 3DTilesNederland
-- Migration: 007_stripe_webhooks.sql
--
-- Reliable and idempotent processing of Stripe
-- webhook events.
-- ==================================================


-- ==================================================
-- Stripe webhook events
-- ==================================================

CREATE TABLE stripe_webhook_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    stripe_event_id VARCHAR(255)
        CHARACTER SET ascii
        COLLATE ascii_bin
        NOT NULL,

    event_type VARCHAR(150) NOT NULL,

    stripe_api_version VARCHAR(50) NULL,

    livemode BOOLEAN NOT NULL DEFAULT FALSE,

    account_id BIGINT UNSIGNED NULL,

    stripe_customer_id VARCHAR(255) NULL,
    stripe_subscription_id VARCHAR(255) NULL,

    stripe_created_at DATETIME NOT NULL,

    payload JSON NULL,

    status ENUM(
        'pending',
        'processing',
        'processed',
        'ignored',
        'failed'
    ) NOT NULL DEFAULT 'pending',

    attempts INT UNSIGNED NOT NULL
        DEFAULT 0,

    next_attempt_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    locked_at DATETIME NULL,
    locked_by VARCHAR(100) NULL,

    last_error TEXT NULL,

    received_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    processed_at DATETIME NULL,

    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_stripe_webhook_event_id (
        stripe_event_id
    ),

    KEY idx_stripe_webhook_event_type (
        event_type
    ),

    KEY idx_stripe_webhook_account (
        account_id
    ),

    KEY idx_stripe_webhook_customer (
        stripe_customer_id
    ),

    KEY idx_stripe_webhook_subscription (
        stripe_subscription_id
    ),

    KEY idx_stripe_webhook_pending (
        status,
        next_attempt_at,
        id
    ),

    KEY idx_stripe_webhook_locked (
        status,
        locked_at
    ),

    KEY idx_stripe_webhook_received (
        received_at
    ),

    CONSTRAINT fk_stripe_webhook_account
        FOREIGN KEY (account_id)
        REFERENCES accounts (id)
        ON DELETE SET NULL

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;