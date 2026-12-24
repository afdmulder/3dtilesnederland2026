# Phase 5.2b — Billing subscription projection

The billing API's complete subscriptions response for accounts.uuid is the
input for a pure local projection. Do not apply a callback snapshot directly;
a delayed notification can describe obsolete state. A later reconciliation
service will retrieve the latest central view and serialize retrieval and
application per account, with bounded retries.

## Contract

Use `BillingSubscriptionProjection::project($accountUuid, $response,
$knownCustomerId, $knownSubscriptionId)`. The known identifiers are from the
existing account_subscriptions row (or null). The return value contains
plan_code, stripe_customer_id, stripe_subscription_id, status,
current_period_start, current_period_end, cancel_at_period_end.

- STANDARD quantity one maps to DATA. Stripe active/trialing may be eligible
  for access only through existing SubscriptionService::requireApiAccess,
  which also tests the UTC period, account, plan and owner.
- Other known current statuses are preserved (incomplete, past_due, unpaid,
  paused); existing authorization denies them.
- No current subscription maps to FREE, with cancelled status if there
  is terminal history. Stripe canceled and incomplete_expired are terminal.
  A previously known terminal subscription ID is retained.
- The dates are UTC DATETIME strings. The effective access end is the earlier
  of current_period_end and a valid cancel_at. A later cancel_at cannot extend
  the confirmed period. Scheduled cancellation alone does not revoke access.
- Missing, partial or invalid dates/cancellation fields produce two null
  dates, so the existing authorization denies the period once applied.
- Reject ambiguous or inconsistent identity, unknown status, missing
  previously known subscription, duplicate IDs, multiple nonterminal
  subscriptions, unexpected product/quantity. Rejection is not FREE, and must
  never grant DATA. The integration must handle a verified invalid snapshot
  explicitly (quarantine/deny effective access and queue key resync after
  safe ownership verification), not silently acknowledge it or overwrite a
  different account. Transport/auth failures are distinct from verified
  invalid snapshots; retry and never extend the last confirmed period.
- A 404 customer not found from the API is handled by the future reconciliation
  service. It must not silently erase a previously linked billing customer.
- Do not infer cancelled_at from current_period_end or notification receipt.
  The central snapshot does not contain actual cancellation time.

## Next integration

Validate HMAC of raw callback body and timestamp, deduplicate event IDs
durably, fetch central current state by authenticated account UUID, and
transactionally apply the projection and enqueue affected key syncs.
Retain existing lock order (owner user, account, subscription, API keys).
Do not reset user-controlled API key status. Never call external systems
inside a long-running SQL transaction. Serialize refresh and apply across
all entry points per account; notifications alone do not guarantee delivery.
Keep periodic reconciliation and expiry checks for missed notifications.
A browser return must never grant access.

This package does not implement callback, persistence, refresh locking,
worker or UI. It has no effect on access until explicitly integrated.

## Price

Seed 004 changes only DATA monthly price from 500 to 795 EUR cents.
Central billing STANDARD is already set to 795 cents. Existing API-key
limits, origin limits and dataset entitlements remain unchanged.
Run seed locally only after verifying environment; do not re-run historical seeds
or change live data as part of this package installation.
