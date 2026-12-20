# Changelog

## [0.3.0] - 2026-12-20
- Added public DEMO delivery without API key or origin restrictions.
- Added DATA delivery using dataset-specific current prefixes.
- Preserved backward compatibility with the legacy Ommoord route.
- Added mandatory API key expiration validation.
- Added dataset code and object path validation.
- Isolated DEMO and DATA object prefixes.
- Preserved private R2 storage and SHA-256 KV authorization.
- Added 66 local regression and security tests.
- Passed all 113 local Worker tests.
- Prepared 48 live API smoke tests.
- Prepared DEMO and DATA fixtures in the TEST R2 bucket.
- Prepared dedicated DATA and expired API test keys.
- Successfully deployed to Cloudflare TEST (bd2f4e2a).
- Passed all 48 live API smoke tests.
- Verified DEMO and DATA response headers and content.
- Verified explicit API key expiration rejection.
- Verified public DEMO and secured DATA rendering in Cesium Sandcastle.
- Verified rejection of unknown API keys in Cesium Sandcastle.
- Verified legacy Ommoord rendering in 3DCityTour with the authorized key.
- Production deployment remains pending.

## [0.2.0] - 2026-12-14
- Replaced fixed secret authorization with SHA-256 key lookup in Workers KV.
- Added per-customer origins, datasets, active status and expiry checks.
- Verified independent customers, revocation, reactivation and expiry.
- Verified 3DCityTour and Cesium Sandcastle rendering.
- Removed obsolete TEST_API_KEY secret.

## [0.1.0] - 2026-12-14
- Initial private R2 delivery via Cloudflare Worker and fixed secret.
- Added origin restrictions and path-based API key.
- Configured custom test domain and disabled workers.dev access.
