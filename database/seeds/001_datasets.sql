-- ==================================================
-- 3DTilesNederland
-- Seed: 001_datasets.sql
--
-- Initial national dataset catalog.
-- ==================================================


-- ==================================================
-- Register datasets
-- ==================================================

INSERT INTO datasets (
    uuid,
    code,
    name,
    description,
    status,
    sort_order
)
VALUES
(
    UUID(),
    'buildings_nl',
    JSON_OBJECT(
        'nl', 'Gebouwen Nederland',
        'en', 'Buildings Netherlands'
    ),
    JSON_OBJECT(
        'nl', 'Landelijke 3D-dataset van gebouwen in Nederland.',
        'en', 'Nationwide 3D dataset of buildings in the Netherlands.'
    ),
    'draft',
    10
),
(
    UUID(),
    'trees_nl',
    JSON_OBJECT(
        'nl', 'Bomen Nederland',
        'en', 'Trees Netherlands'
    ),
    JSON_OBJECT(
        'nl', 'Landelijke 3D-dataset van individuele bomen in Nederland.',
        'en', 'Nationwide 3D dataset of individual trees in the Netherlands.'
    ),
    'draft',
    20
),
(
    UUID(),
    'streetlights_nl',
    JSON_OBJECT(
        'nl', 'Lichtmasten Nederland',
        'en', 'Streetlights Netherlands'
    ),
    JSON_OBJECT(
        'nl', 'Landelijke 3D-dataset van lichtmasten in Nederland.',
        'en', 'Nationwide 3D dataset of streetlights in the Netherlands.'
    ),
    'draft',
    30
),
(
    UUID(),
    'forests_nl',
    JSON_OBJECT(
        'nl', 'Bossen Nederland',
        'en', 'Forests Netherlands'
    ),
    JSON_OBJECT(
        'nl', 'Landelijke 3D-dataset van bosgebieden in Nederland.',
        'en', 'Nationwide 3D dataset of forest areas in the Netherlands.'
    ),
    'draft',
    40
);


-- ==================================================
-- Register initial current versions
-- ==================================================

INSERT INTO dataset_versions (
    uuid,
    dataset_id,
    version,
    storage_prefix,
    entrypoint,
    status
)
SELECT
    UUID(),
    id,
    'current',
    CONCAT(code, '/current/'),
    'tileset.json',
    'draft'
FROM datasets
WHERE code IN (
    'buildings_nl',
    'trees_nl',
    'streetlights_nl',
    'forests_nl'
);


-- ==================================================
-- Assign current versions
-- ==================================================

UPDATE datasets d

INNER JOIN dataset_versions v
    ON v.dataset_id = d.id
   AND v.version = 'current'

SET d.current_version_id = v.id

WHERE d.code IN (
    'buildings_nl',
    'trees_nl',
    'streetlights_nl',
    'forests_nl'
);