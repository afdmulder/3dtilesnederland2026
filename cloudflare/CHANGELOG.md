# Changelog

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
