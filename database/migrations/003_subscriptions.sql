-- ==================================================
-- 3DTilesNederland
-- Migration: 003_subscriptions.sql
--
-- Subscription plans, account subscriptions
-- and dataset entitlements.
-- ==================================================


-- ==================================================
-- Subscription plans
-- ==================================================

CREATE TABLE subscription_plans (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,

    code VARCHAR(50) NOT NULL,

    name JSON NOT NULL,
    description JSON NULL,

    price_monthly_cents INT UNSIGNED NOT NULL
        DEFAULT 0,

    currency CHAR(3) NOT NULL
        DEFAULT 'EUR',

    api_access_enabled BOOLEAN NOT NULL
        DEFAULT FALSE,

    max_api_keys INT UNSIGNED NOT NULL
        DEFAULT 0,

    max_origins_per_key INT UNSIGNED NOT NULL
        DEFAULT 0,

    stripe_price_id VARCHAR(255) NULL,

    active BOOLEAN NOT NULL DEFAULT TRUE,

    sort_order INT UNSIGNED NOT NULL DEFAULT 0,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_subscription_plans_code (code),

    UNIQUE KEY uq_subscription_plans_stripe_price (
        stripe_price_id
    ),

    KEY idx_subscription_plans_active (active)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ==================================================
-- Account subscriptions
-- ==================================================

CREATE TABLE account_subscriptions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    account_id BIGINT UNSIGNED NOT NULL,

    subscription_plan_id SMALLINT UNSIGNED NOT NULL,

    stripe_customer_id VARCHAR(255) NULL,
    stripe_subscription_id VARCHAR(255) NULL,

    status ENUM(
        'free',
        'incomplete',
        'trialing',
        'active',
        'past_due',
        'unpaid',
        'paused',
        'cancelled'
    ) NOT NULL DEFAULT 'free',

    current_period_start DATETIME NULL,
    current_period_end DATETIME NULL,

    cancel_at_period_end BOOLEAN NOT NULL
        DEFAULT FALSE,

    cancelled_at DATETIME NULL,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_account_subscriptions_account (
        account_id
    ),

    UNIQUE KEY uq_account_subscriptions_stripe_customer (
        stripe_customer_id
    ),

    UNIQUE KEY uq_account_subscriptions_stripe_subscription (
        stripe_subscription_id
    ),

    KEY idx_account_subscriptions_plan (
        subscription_plan_id
    ),

    KEY idx_account_subscriptions_status (
        status
    ),

    KEY idx_account_subscriptions_period_end (
        current_period_end
    ),

    CONSTRAINT fk_account_subscriptions_account
        FOREIGN KEY (account_id)
        REFERENCES accounts (id)
        ON DELETE RESTRICT,

    CONSTRAINT fk_account_subscriptions_plan
        FOREIGN KEY (subscription_plan_id)
        REFERENCES subscription_plans (id)
        ON DELETE RESTRICT

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ==================================================
-- Subscription plan dataset entitlements
-- ==================================================

CREATE TABLE subscription_plan_datasets (
    subscription_plan_id SMALLINT UNSIGNED NOT NULL,

    dataset_id BIGINT UNSIGNED NOT NULL,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (
        subscription_plan_id,
        dataset_id
    ),

    KEY idx_subscription_plan_datasets_dataset (
        dataset_id
    ),

    CONSTRAINT fk_subscription_plan_datasets_plan
        FOREIGN KEY (subscription_plan_id)
        REFERENCES subscription_plans (id)
        ON DELETE CASCADE,

    CONSTRAINT fk_subscription_plan_datasets_dataset
        FOREIGN KEY (dataset_id)
        REFERENCES datasets (id)
        ON DELETE RESTRICT

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;