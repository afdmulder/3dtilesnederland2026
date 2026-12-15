# 3DTilesNederland — Database Foundation

**Status:** LOCAL foundation completed, 14 December 2026
**Repository:** `3dtilesnederland2026`

## 1. Purpose and architecture

3DTilesNederland is an independent commercial 3D Tiles distribution service. It has its own database, authentication, accounts, subscriptions and release cycle, separate from 3DCityTour.

MariaDB is the authoritative source for accounts, subscriptions, datasets and API access rights. PHP manages the business logic. Cloudflare Workers serve tiles from private R2 storage and will validate effective access rights against Workers KV, without querying MariaDB for each tile request.

```mermaid
flowchart LR
    Portal[Customer portal] --> PHP[PHP backend]
    PHP --> DB[(MariaDB)]
    DB --> Queue[API key sync queue]
    Queue --> Sync[PHP sync processor]
    Sync --> KV[Workers KV]
    Viewer[3D viewer] --> Worker[Cloudflare Worker]
    KV --> Worker
    Worker --> R2[Private R2 bucket]
    Stripe --> PHP
    Worker -. planned analytics .-> Analytics[Analytics Engine]
    Analytics -. periodic import .-> DB
```

The dynamic KV authentication proof of concept has been tested separately. The PHP business logic, Stripe integration, automatic KV synchronization and analytics imports are not yet implemented.

## 2. Environments

| Environment | Database | Status |
|---|---|---|
| LOCAL | `u310942610_3dtiles_local` | Created and tested on Hostinger |
| TEST | `u310942610_3dtiles_test` | Planned |
| PROD | `u310942610_3dtiles_prod` | Planned |

LOCAL refers to the development environment, not the physical location of the database. Development takes place on the MacBook while MariaDB is hosted remotely.

Use separate database credentials and environment files. Never commit passwords, API keys, Stripe secrets or Cloudflare API tokens. The local `.env` is ignored by Git. Server environment files are intended to reside outside the public web root, under `/home/u310942610/private/3dtilesnederland/`.

## 3. Connection configuration

`config/bootstrap.php` loads the selected environment and validates its identity. `config/database.php` creates and reuses a validated PDO connection.

- Exact database-name validation before and after connecting.
- Native prepared statements, exception-based error handling and utf8mb4.
- Remote connections require a readable CA bundle and certificate verification; the TLS cipher is checked after connecting.
- LOCAL INFILE and persistent PDO connections are disabled.
- Session time zone is explicitly set to UTC (`+00:00`).
- Strict SQL mode is required or enabled for the session.
- ANSI_QUOTES and NO_BACKSLASH_ESCAPES are rejected because the SQL parser does not support them.

The LOCAL connection was tested with MariaDB 12.3.4, utf8mb4_unicode_ci and TLS_AES_256_GCM_SHA384. Session settings do not change global server configuration.

## 4. Schema inventory

| Area | Tables | Purpose |
|---|---|---|
| Maintenance | schema_migrations, schema_seeds | Execution history and SHA-256 checksums |
| Identity | users, user_identities, auth_tokens | User identity and authentication tokens |
| Audit | audit_log | Security and business events |
| Accounts | accounts, account_members | Personal or organization accounts and member roles |
| Catalog | datasets, dataset_versions | Dataset identities and publications |
| Subscriptions | subscription_plans, account_subscriptions, subscription_plan_datasets | Plans, current subscriptions and dataset entitlements |
| API access | api_keys, api_key_origins, api_key_datasets | Hashed credentials and access restrictions |
| Synchronization | api_key_sync_queue | Durable KV synchronization outbox |
| Analytics | api_usage_daily, api_usage_import_runs | Daily usage aggregates and import history |
| Payments | stripe_webhook_events | Durable webhook processing and deduplication |

Total: 20 base tables and 7 views. All base tables use InnoDB.

## 5. Account and subscription model

Users represent people; accounts represent the customer and billing entity. Accounts may be personal or organizational. Membership roles are owner, editor and viewer. The future registration workflow must create a personal account and its owner membership transactionally. The application must enforce owner invariants and membership permissions.

Each account has at most one current subscription. Subscription history is represented through audit and payment events rather than multiple current subscription rows. API keys belong to accounts, not individual users.

Initial plans:

| Plan | Monthly catalog price | API access | Max keys | Max origins/key |
|---|---:|---|---:|---:|
| FREE | EUR 0.00 | No | 0 | 0 |
| DATA | EUR 5.00 | Yes | 5 | 10 |

The key and origin limits are provisional. VAT treatment, usage limits, grace periods and Stripe price IDs remain to be decided. No billing is active.

## 6. Dataset catalog

| Code | Initial storage prefix |
|---|---|
| buildings_nl | buildings_nl/current/ |
| trees_nl | trees_nl/current/ |
| streetlights_nl | streetlights_nl/current/ |
| forests_nl | forests_nl/current/ |

Each dataset has a permanent identity and a separate version record. Initially only the `current` version is registered. Both dataset and version are draft, with the current-version pointer assigned in advance. A pointer alone does not authorize publication. The DATA plan is linked to all four datasets; FREE has no dataset entitlements.

Before publication, verify the R2 objects, source attribution, licenses, entrypoint, size, object count and 3D Tiles specification version. Unknown metadata remains NULL. The future Worker must map the stable public dataset URL to the current storage prefix. Replacing current content in place requires care to avoid mixed-version tiles; immutable version paths may be introduced later.

## 7. API keys and KV synchronization

The tested proof of concept uses 128-bit random URL-safe keys (22 characters). The database stores a SHA-256 hash and an eight-character display prefix, never the full key. Show the full key only at creation. Restrict each key to normalized exact origins and selected datasets.

Effective access must be calculated from account status, subscription eligibility, plan entitlements, key status and expiry, selected datasets and publication status. CORS/origin restrictions are not a substitute for authentication: non-browser clients can spoof Origin. URL keys are visible to clients and must not be logged.

The intended synchronization procedure is:

1. Update rights and increment sync_version in the same database transaction that inserts an outbox job.
2. A PHP processor recomputes current effective rights and writes the KV entry indexed by key hash.
3. Serialize writes per key, handle stale jobs and retry transient failures.
4. Update synced_version and last_synced_at after a successful KV write.

Account, subscription, plan and dataset changes must enqueue affected keys. KV is eventually consistent: a successful write does not prove global propagation or immediate revocation. Queue recovery, concurrency and retry behavior still require implementation and tests.

## 8. Analytics

Do not insert a MariaDB record for each tile request. The proposed approach is Cloudflare Analytics Engine followed by periodic imports of UTC daily aggregates per account, API key and dataset.

The schema records request counts, successes, errors, cache hits/misses, R2 reads and bytes served. A unique daily key supports replacement/upsert of recalculated totals rather than additive retries. Composite foreign keys enforce account ownership consistency.

Sampling, late data, byte-count semantics, method classification and import completeness must be addressed before implementation. Estimated usage is suitable for reporting and cost analysis, not exact billing or hard quotas. Analytics pricing and limits remain unverified for this implementation.

## 9. Stripe integration

The webhook table supports unique event IDs, processing states, retries, locks and optional payload retention. Future processing must verify signatures and environment, persist accepted events, and apply subscription updates idempotently. Events may arrive out of order; retrieve current Stripe state when necessary.

Subscription changes, audit records and KV synchronization jobs should be committed atomically. Payment failure and cancellation policies remain to be defined. Minimize retained personal data and define payload retention. No Stripe secrets belong in database records or Git.

## 10. Administrative views

| View | Purpose |
|---|---|
| admin_user_overview | Users and membership counts |
| admin_account_overview | Accounts, plans and API key counts |
| admin_subscription_overview | Subscription counts and estimated MRR |
| admin_dataset_overview | Catalog and registered publication metadata |
| admin_api_key_overview | Key metadata and synchronization state |
| admin_api_usage_monthly | Monthly account usage aggregates |
| admin_system_health | Queue, import, migration and publication indicators |

Views use SQL SECURITY INVOKER and omit password hashes, key hashes and webhook payloads. MRR is a catalog-price estimate, not recognized revenue or payment reconciliation. Active key counts do not necessarily represent effective access. Health indicators are diagnostic counts, not proof of end-to-end availability.

## 11. Migrations and seeds

Run from the repository root:

```bash
php scripts/test-database.php
php scripts/migrate.php
php scripts/seed.php
```

Select LOCAL, TEST or PROD as appropriate. Apply migrations before seeds. Production requires explicit confirmation. Both runners validate database identity, use a shared database advisory lock and check recorded file checksums. Applied SQL files must never be edited; add a new numbered file instead.

### Migrations

1. `001_initial_schema.sql`
2. `002_datasets.sql`
3. `003_subscriptions.sql`
4. `004_api_keys.sql`
5. `005_api_key_sync.sql`
6. `006_api_usage.sql`
7. `007_stripe_webhooks.sql`
8. `008_admin_views.sql`

Migration statements execute individually. MariaDB DDL may implicitly commit. A failed migration can leave partial schema changes; stop, inspect and recover deliberately before retrying. Do not blindly remove migration history or rerun failed DDL.

### Seeds

1. `001_datasets.sql`
2. `002_subscription_plans.sql`
3. `003_subscription_plan_datasets.sql`

Seeds use transactions and are restricted to trusted INSERT, UPDATE and DELETE statements. Each seed and its history record commit together. Do not use DDL or implicit-commit statements in seeds.

### SQL parser

`scripts/lib/sql-parser.php` splits supported SQL statements while handling quoted strings, identifiers and ordinary comments. It is not a general SQL interpreter. DELIMITER, stored routine scripts and executable comments are unsupported. Avoid changing SQL mode within migration or seed files.

## 12. Validation completed in LOCAL

- Secure remote PDO connection and database identity validation.
- Eight migrations and three seeds applied; no pending files on rerun.
- Seven administrative views created; ten health indicators returned zero during initial validation.
- Four draft datasets, two plans and four DATA entitlements verified.
- Seed rollback verified by an intentional duplicate primary key error; original price, entitlements and seed history preserved.
- Migration and seed checksum mismatch detection verified.
- Shared advisory lock tested against both runners.
- SQL parser unit tests passed (16 cases).
- Connection and runner regression checks completed after UTC and strict-mode configuration changes.

The current connection test lists 27 database objects (20 tables and 7 views). It does not separately display the effective session time zone and SQL mode.

## 13. Remaining work before production

- Create and validate separate TEST and PROD databases and credentials.
- Verify remote database IP allowlisting and deployment environment selection; keep private files outside the public root.
- Implement authentication, account creation, authorization and customer portal.
- Implement API key lifecycle and reliable KV synchronization.
- Publish and validate the national datasets in private R2 storage.
- Implement Worker current-prefix mapping, caching, range support as needed, rate limits and analytics.
- Configure Stripe and test payment, cancellation, retry and webhook flows.
- Confirm commercial terms, VAT, licenses, quotas and retention policies.
- Establish backups, restore tests and production deployment procedures.

LOCAL schema completion is not a production-readiness certification. TEST and PROD remain untouched during this phase.
