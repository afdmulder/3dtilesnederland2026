# Phase 5.3c — billing-to-TEST-KV integration

Explicit opt-in:

    MIGRATION_ENV=local php scripts/test-billing-kv-end-to-end.php --allow-test-kv

Uses local database u310942610_3dtiles_local and the existing fixed
3dtilesnederland-api-keys-test namespace (fe8156715abd4e98adab85ab9eca8b20).
CloudflareKvService also enforces exact TEST account and namespace.
Never run with production credentials or alter those guards.
Stop local sync, reconciliation, billing workers before running.

The test generates one random key hash (no usable raw key retained), checks
it is absent, takes the existing synchronization lock, creates synthetic
personal account/user/key, and adds a synthetic LOCAL published dataset
and temporary DATA-plan entitlement. No R2 files, existing key assignments
or production resources modified. The test-specific queues are shadowed by
connection-scoped TEMPORARY TABLEs so real queue entries are never consumed.
The synthetic entitlement has no corresponding real data.

For each phase, call signed inbox accept, process via real billing worker
and reconciler with a simulated trusted central subscriptions response, claim
the isolated real key-sync job, compare the effective payload to independently
specified expected data, execute actual TEST KV write, poll readback until
exactly matching, confirm queue and synced_version.

Phases: activation, renewal, scheduled cancellation (earlier effective end),
final cancellation (inactive KV record with empty origins/datasets).
The callback itself claims obsolete subscription state intentionally; current
central state determines rights. This tests the signed inbox-to-KV chain,
not the HTTP receiver, actual Stripe notifications, actual billing-server
responses, R2 delivery or edge Worker HTTP behavior. Those remain separate
acceptance tasks.

The test may take several minutes: each KV readback is polled every five
seconds for up to 180 seconds because KV propagation is eventual. A timeout
fails the test and triggers cleanup; do not extend/retry writes blindly.

Finally delete only the verified-new synthetic TEST key (even after an
uncertain write), verify absence, remove temporary LOCAL database fixtures,
drop shadow queues and release key sync lock. A process kill or failed
cleanup may leave a temporary key/fixture; the script prints its exact tag
and hash for inspection. No production changes or cron changes. Do not start
workers if cleanup is incomplete.

Expected: Passed: 40; Failed: 0; Result: OK.
