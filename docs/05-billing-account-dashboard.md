# LOCAL billing account dashboard

The existing LOCAL database is the confirmed entitlement projection.
GET /api/billing/account.php reads it. POST actions refresh, checkout and portal
require the user's authenticated personal owner session and fresh CSRF token.
The browser never supplies an account ID or Stripe identifier. The server
resolves the account UUID from its own database. Only the exact existing
Billing TEST URL is allowed (https://billing-test.urbanpixels.nl/api/v1).
Checkout must return a cs_test_ session. No PROD/TEST website endpoints are enabled.

Checkout and portal now open directly from one click in a separate tab. A fallback link is shown only if automatic opening fails. Retain the original LOCAL account tab.
The central service's return URL is unchanged: Stripe may return to TEST, not
localhost. Close that tab after checkout and return to the original LOCAL tab.
The dashboard loads confirmed local state and retrieves the central subscription
snapshot on opening the account, manually on status refresh, and periodically
while waiting after opening Stripe (up to 5 minutes, visible tab only).
Refresh reuses BillingSubscriptionReconciler and its existing transaction,
identity checks and key outbox. The LOCAL cli-server is now permitted in addition
to LOCAL CLI; the reconciliation database guard remains. No subscription grant
is based on a return URL or on a checkout success message.

A central TEST notification may be sent to a TEST website callback rather than
LOCAL. This does not update the LOCAL database; the authenticated pull does.
Check the central notification queue during acceptance; a local-only UUID may
not exist in TEST. No callback URL or registered return URL is changed by this patch.

Checkout request IDs are non-secret random values retained in the browser per
LOCAL account, so retries reuse the existing central request. For a conflict,
refresh first. An explicit new request is only offered after a conflict; central
billing still rejects existing open checkouts or active subscriptions.
Expired/failed checkout recovery is subject to existing central policy.

## Verify before Checkout

- Local .env: BILLING_ENABLED=true, BILLING_API_URL exact TEST URL,
  BILLING_CLIENT_ID=3dtilesnederland-local, relevant TEST client secret.
- php scripts/check-billing-connection.php
- Verify test Stripe STANDARD price EUR 7.95 in Billing TEST.
- Check registered TEST return/callback URLs; do not change production settings.
- Verify unauthenticated API returns 401. Use only Stripe test card details.
- Initial account displays FREE and DATA price from local subscription_plans.
- Start Checkout, open Stripe test page, and inspect EUR 7.95 before paying.
- Complete testing, return to LOCAL tab, wait for refresh or click Status verversen.
- Confirm DATA, active period, API access and quotas. Manage via portal and test
  scheduled cancellation. Do not expect actual expiry until billing period ends.
- API-key management UI and real end-to-end notification delivery to TEST
  application remain separate acceptance steps.

Tests: PHP view test and existing reconciliation regression test, npm test.
Do not deploy the local dev server, change callback secrets, or upload .env.
