# Phase 5.3b.2 — durable notification processing

LOCAL CLI only. Run after migration 010. The entry script
scripts/process-billing-notifications.php loads the local .env, verifies the
configured billing application and STANDARD product, then processes due
notifications. It is not scheduled or invoked by the HTTP receiver.

A single named database lock serializes worker instances within LOCAL.
A batch (1–100) reads pending due rows with attempts < 12. For each row,
call BillingSubscriptionReconciler::refresh using the account UUID and a
trusted BillingClient::getSubscriptions fetch. The notice subscription ID
is only for investigation; the current full response determines the rights.
The reconciler serializes per-account fetch/apply without a long SQL transaction
and atomically commits the local subscription and existing API-key outbox.

Only after that succeeds does the worker mark the inbox event processed.
If interrupted between reconciliation commit and inbox acknowledgement, the
notice remains pending; retrying the latest state is idempotent and does not
duplicate key-sync jobs for unchanged state. No direct Cloudflare calls.

Runtime/auth/database failures and verified quarantines retain a retryable
pending event and increment attempts. Retry delay: 30, 60, 120 seconds etc.,
capped at 3600 seconds. After 12 failed attempts, mark failed and stop retries.
No secret, URL, raw exception or payload stored in last_error. Unexpected
programming/logic failures abort and leave pending events to investigate.
A failure to mark processed does not undo the committed reconciliation;
the event can safely run again. A foreign identity may never grant access.
On transport failure the last confirmed state is retained without extending
expiry. A verified quarantine can deny access while retrying.

Read-only operational query:

    SELECT id,event_id,account_uuid,status,attempts,next_attempt_at,last_error
    FROM billing_notifications
    WHERE status='failed' OR (status='pending' AND attempts>0)
    ORDER BY id;

Investigate before manual requeue. Do not remove deduplication rows or
blindly reset attempts. The worker reports retries/failed in its summary;
existing exhausted rows need monitoring even on a successful empty run.
No automatic periodic full-account reconciliation yet; renewal relies on
notifications and confirmed-period expiry until that is implemented.
No deployment or production schedule yet.

## LOCAL test

Run scripts/test-billing-notification-worker.php with the independently
running local key sync and billing workers stopped. Uses the same key sync
advisory lock, synthetic signed inbox events, synthetic personal account/key
and fake fetch function (no Stripe or central billing calls, no Cloudflare
writes). Tests current-state processing, retries, quarantine, batch limits,
simulated interruption between commit and acknowledgement, and terminal
cancellation. Removes fixtures in finally; a hard process kill can leave
tagged fixture rows, inspect before starting workers.

Expected 23/23 tests. This is a local integration test, not proof of actual
HTTP callback delivery, multi-process concurrency, real KV propagation,
scheduled reconciliation or production readiness.
