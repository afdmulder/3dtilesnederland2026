# Phase 5.2a — Billing client

3DTilesNederland uses the existing central billing API; no Stripe SDK or
direct Stripe access in this product. The external user ID is accounts.uuid
(UUID v4). Local DATA maps to billing product standard. FREE has no paid
Stripe product. This client makes no entitlement decisions.

Local .env configuration (maintained manually; not committed):

    BILLING_ENABLED=false
    BILLING_API_URL=
    BILLING_CLIENT_ID=3dtilesnederland-local
    BILLING_CLIENT_SECRET=

Enable only after configuring the correct billing TEST endpoint and the
3dtilesnederland-local credential in central Billing TEST. APP_ENV=local may target billing TEST for
integration tests. Confirm the URL and credential environment independently:
the current billing application endpoint identifies the application but does
not return the central APP_ENV. Do not configure production credentials in
local development. Remote connections require HTTPS; only LOCAL may use HTTP
on loopback. Redirects are not followed. No configuration is modified by this
update. Add the above placeholders to .env.example if not already present.

Run `php scripts/test-billing-client.php` without configuration. The fake
transport tests the request contract and response/error handling without any
network or database side effects.

After configuring local .env, run `php scripts/check-billing-connection.php`.
It only reads /health, /ready, /application and /products. It does not create
customers, checkout sessions or subscriptions.

Future authenticated endpoints must derive account UUID from the current
authorized account, not from an arbitrary request parameter. Reuse checkout
request IDs after uncertain results. A return from Checkout is not evidence
of payment. 404 from /subscriptions or /portal means no known customer; do
not treat network or authorization errors as absence. The next phase must
validate snapshots, reconcile ownership, status, timestamps and synchronize
API-key entitlement updates. No frontend or payment is enabled here.
