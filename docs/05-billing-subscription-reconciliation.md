# Phase 5.3a — transactional reconciliation

LOCAL CLI only, matching the current API-key synchronization environment.
No HTTP callback, cron, checkout or production behavior is enabled.
No migration needed: reuse account_subscriptions and api_key_sync_queue.

Trusted usage, after authorization and with the appropriate environment:

    $client = new BillingClient();
    $result = BillingSubscriptionReconciler::refresh(
        $pdo, $accountUuid, [$client, 'getSubscriptions']
    );

The callable is for trusted server-side retrieval and test substitution only.
Do not pass snapshots supplied by a browser/client or use a callback body
as the authoritative state. The API response is retrieved under one
database advisory lock per account; network I/O is outside the SQL
transaction. All future refresh entry points must use the same lock.
Caller must not have an existing transaction. APP_ENV, database name and
LOCAL CLI are checked before any writes. Only personal accounts supported.

Within a transaction, lock and recheck the owner, account and subscription,
resolve the projection and local plan, then lock keys and increment versions
and insert pending queue rows. Preserve key status, key expiry, origin and
dataset configuration. Existing sync service computes the effective access
and caps it at the earlier of subscription end and key expiry.
Updates, queue rows and audit event commit atomically. Duplicate identical
snapshots are no-ops; uniqueness conflicts or SQL errors roll back completely.
No direct Cloudflare calls. Existing key sync and eventual consistency
remain in effect. Revocation is not instantaneous until KV sync propagates;
the previously confirmed expiry limits access if delivery is delayed.

Malformed/ambiguous data with confirmed existing customer and account UUID
clears usable period dates (quarantine) and queues synchronization, without
changing identities or other subscription fields. Foreign/mismatched
identities or an invalid first snapshot are rejected, not applied. Network
failures, 404, unavailable authentication, and transport failures leave
the last confirmed state untouched and must be retried/monitored. No
extension on failure. Missing dates in an otherwise valid snapshot persist
as null; existing authorization denies access. A subsequent valid refresh
can recover a quarantined account. Quarantine result is explicit;
future callback must not silently acknowledge a malformed event as healthy.
Actual cancelled_at is not provided by billing; preserve known terminal
timestamp and clear stale cancellation timestamps for current plans.

Audit log records changed subscription status/queue counts, without secrets.
No event ID deduplication yet; no event receiver yet. Future callback must
validate signed raw request, durably record event ID, authenticate local
account identity, refresh current state, and distinguish retries/quarantine.
A periodic reconciliation strategy and TEST/PROD-safe worker configuration
are still required. Existing sync implementation is not deployable to
TEST/PROD as-is: do not remove its environment guard casually.

## LOCAL integration test

Requires seed 004 applied and existing migrations. Stop independently running
local sync/reconciliation jobs while running this test. Test takes existing
sync advisory lock, uses uniquely named synthetic users/accounts/keys,
fake billing fetches only, and does not connect to Stripe or Cloudflare.
Fixtures and their audit/queue rows are cleaned up in finally. A process kill
or cleanup error can leave uniquely tagged temporary fixtures; inspect before
starting workers. Do not run against production or test database.

    php scripts/test-billing-subscription-reconciler.php

Expected 33/33. Includes real database transactions, date changes, status
transitions, effective payload checks, identity isolation, idempotency and
forced queue uniqueness failure. Does not prove concurrent-process behavior,
network reconciliation, actual KV delivery or callback acceptance.
