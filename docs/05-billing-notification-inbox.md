# Phase 5.3b.1 — signed notification inbox

This is a LOCAL-only durable receiver for the central billing service's
callback protocol, separate from the historical stripe_webhook_events table
(which describes raw Stripe events and has a different schema). Migration 010
creates billing_notifications. No existing records or tables are changed.

The local development router exposes POST /api/billing/notification.php.
The endpoint requires APP_ENV=local, PHP cli-server, BILLING_ENABLED=true
and BILLING_CALLBACK_ENABLED=true. Default to false. Configure the following
placeholders manually in .env.example (no real secret in Git):

    BILLING_CALLBACK_ENABLED=false
    BILLING_CALLBACK_SECRET=

This is the separate callback signing secret from billing manage-app.php
set-callback, not the API client secret. Do not register a real callback URL or
rotate an existing secret for this local-only step. A test-generated secret
can be used for future local HTTP smoke tests.

Protocol: JSON content type, X-Billing-Timestamp (seconds), X-Billing-Signature
(lowercase hex HMAC-SHA256 of timestamp + '.' + exact raw bytes). Verify
constant-time equality, max 300 seconds clock skew, max 64 KiB body and
strict event/account/subscription identifiers. Never store or log the secret
or full signed payload. Authenticated notice contents do not grant rights.

Insert via unique event_id in autocommit. A true duplicate is accepted
without changing any existing status or retry state. Conflicting event ID
with different raw digest or identities returns 409. Invalid signatures
return 401, malformed JSON/identifiers 400, large body 413. New accepted
notifications receive HTTP 202 only after durable insert; duplicates HTTP
200. No account or subscription writes in the receiver. Unknown account
UUIDs can be stored, but must be investigated or rejected by the worker;
they must never create local accounts.

The future worker must process pending notices even if the network response
was lost, retrieve fresh subscriptions using the stored account UUID, and
call the existing transactional reconciler. Use per-environment worker
locking; durable retries/backoff and exhausted failure reporting. A lost
worker after applying rights but before marking processed is safe only
because reconciliation is idempotent. Do not trust the callback status or
subscription ID as evidence of payment. Keep the inbox event IDs for
deduplication; any retention policy requires explicit design.

No worker, TEST/PROD endpoint, callback registration or remote deployment
in this update. Do not remove the LOCAL guard without reviewing the server
environment, cron and existing API-key synchronization restrictions.

Tests: migrate LOCAL, then run php scripts/test-billing-notification-inbox.php.
The test uses random fake signing material and one unique event, checks
authentication/structure/deduplication against local DB and deletes its
fixture. No Stripe, central billing, Cloudflare or HTTP connection is made.
Real HTTP and worker acceptance remain outstanding.
