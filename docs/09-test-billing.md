# TEST phase 2: hosted Billing, no public callback or keys

Scope: test.3dtilesnederland.nl only. LOCAL client now uses
3dtilesnederland-local (renamed after phase 2). Hosted TEST uses 3dtilesnederland-test, with its own
credential and Stripe sandbox product price (standard, EUR 795 cents/month).
The separate billing application is already registered. No migration or
billing-service deployment is needed. Production is not enabled.

## Local review

- Lint changed PHP files, run scripts/test-test-account-runtime.php and
  scripts/test-billing-client.php (fake transport), plus existing projection
  and account view tests. Python: python3 -B scripts/test-build-test-stage.py.
- Run npm test in frontend (build and all frontend tests).
- git diff --check; review and commit prior to building a new stage.
- Build with current exact public allowlisted IPs using
  scripts/build-test-stage.py --allow-ip ... --output ~/Downloads/tiles-test-stage-v5.
  No secrets or vendor in stage. Compare manifest: 11 account wrappers and
  one billing wrapper, account.php. No notification or keys wrappers.
- Use rsync dry-run on both targets and existing backups before deployment.
  Do not use --delete. Deploy private files before public files. Keep the
  existing IP restrictions in both .htaccess and wrappers.

## Configuration and activation

Maintain local .env.test as the source for server .env.test; do NOT change
.env (LOCAL) or .env.prod. Keep other working mail, Google and DB values.

    APP_ENV=test
    TEST_ACCOUNT_ENABLED=true
    BILLING_ENABLED=false
    BILLING_API_URL=https://billing-test.urbanpixels.nl/api/v1
    BILLING_CLIENT_ID=3dtilesnederland-test
    BILLING_CLIENT_SECRET=<new separate credential>
    BILLING_CALLBACK_ENABLED=false

Never commit, display or include credentials in a stage. Upload to private
.env.test.upload, inspect only non-secret fields, chmod 600, and back up and
atomically rename to .env.test. Keep callbacks/keys/worker disabled.
On Hostinger from ~/private/3dtilesnederland.nl/test/app, run:

    /opt/alt/php83/usr/bin/php scripts/check-test-billing-connection.php

This CLI checks the exact TEST DB and performs only GET health, ready,
application and products with the new client ID. Its enable flag override
is process-only (not written to .env). It never creates a customer or session.

Only after successful verification and negative HTTP tests (outside-IP 403,
wrong host 403, no authentication 401, no CSRF on authenticated POST 403),
set BILLING_ENABLED=true locally and deploy the .env.test safely again.
No callback registration or worker changes yet.

## Acceptance

1. Sign in, ensure account and Google still work. Check FREE status and use
   Stripe sandbox checkout only. Return to /account/; status refresh reads the
   authenticated central snapshot. Verify the TEST user and subscription in
   UrbanPixels Admin (LIVE TEST SELECT). No browser-supplied account identity.
2. On confirmed DATA, UI shows entitlement, not effective dataset delivery.
   Keys remain hidden and are not requested by JS. No public key endpoint.
   No KV calls. Reconciler retains existing local DB key-queue semantics for
   existing keys, but TEST should have none in this phase.
3. Check portal and termination via Stripe test mode; manually refresh.
   Subscription state depends on successful central webhook and snapshot.
   No automatic cross-server callbacks; browser refresh/poll only.
4. Verify LOCAL remains compatible; PROD remains untouched. Callback routing
   and notification worker are a separate phase because TEST is IP restricted.
