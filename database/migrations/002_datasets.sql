-- ==================================================
-- 3DTilesNederland
-- Migration: 002_datasets.sql
--
-- Dataset catalog and publication version management.
-- ==================================================


-- ==================================================
-- Datasets
-- ==================================================

CREATE TABLE datasets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid CHAR(36) NOT NULL,

    code VARCHAR(100) NOT NULL,

    name JSON NOT NULL,
    description JSON NULL,

    source_name VARCHAR(255) NULL,
    source_url VARCHAR(2048) NULL,

    license_name VARCHAR(255) NULL,
    license_url VARCHAR(2048) NULL,
    attribution TEXT NULL,

    status ENUM(
        'draft',
        'active',
        'inactive',
        'archived'
    ) NOT NULL DEFAULT 'draft',

    sort_order INT UNSIGNED NOT NULL DEFAULT 0,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_datasets_uuid (uuid),
    UNIQUE KEY uq_datasets_code (code),

    KEY idx_datasets_status (status),
    KEY idx_datasets_sort_order (sort_order)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ==================================================
-- Dataset versions
-- ==================================================

CREATE TABLE dataset_versions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid CHAR(36) NOT NULL,

    dataset_id BIGINT UNSIGNED NOT NULL,

    version VARCHAR(50) NOT NULL,

    storage_prefix VARCHAR(512) NOT NULL,

    entrypoint VARCHAR(255) NOT NULL
        DEFAULT 'tileset.json',

    tileset_format ENUM(
        '3dtiles'
    ) NOT NULL DEFAULT '3dtiles',

    tileset_spec_version VARCHAR(20) NULL,

    size_bytes BIGINT UNSIGNED NULL,
    object_count BIGINT UNSIGNED NULL,

    release_notes JSON NULL,

    status ENUM(
        'draft',
        'published',
        'deprecated',
        'archived'
    ) NOT NULL DEFAULT 'draft',

    published_at DATETIME NULL,

    created_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_dataset_versions_uuid (uuid),

    UNIQUE KEY uq_dataset_versions_version (
        dataset_id,
        version
    ),

    UNIQUE KEY uq_dataset_versions_dataset_id (
        dataset_id,
        id
    ),

    KEY idx_dataset_versions_status (
        dataset_id,
        status,
        published_at
    ),

    CONSTRAINT fk_dataset_versions_dataset
        FOREIGN KEY (dataset_id)
        REFERENCES datasets (id)
        ON DELETE RESTRICT

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- ==================================================
-- Current dataset version
-- ==================================================

ALTER TABLE datasets

    ADD COLUMN current_version_id
        BIGINT UNSIGNED NULL
        AFTER attribution,

    ADD CONSTRAINT fk_datasets_current_version
        FOREIGN KEY (id, current_version_id)
        REFERENCES dataset_versions (dataset_id, id)
        ON DELETE RESTRICT;