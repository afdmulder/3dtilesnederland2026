# TEST phase 3 — automatic billing notifications

Scope: hosted TEST only; LOCAL and PROD stay unchanged. This supersedes the
"no callback" deployment restriction of phase 2 after explicit acceptance.
The existing Stripe webhook and central notify.php stay unchanged. The separate
application 3dtilesnederland-test owns its existing Stripe sandbox product.

## Flow and boundaries

Stripe -> central billing snapshot -> signed POST
/api/billing/notification.php -> durable billing_notifications inbox ->
private TEST CLI worker -> authenticated central snapshot -> TEST account
subscription. No browser refresh is required. The callback payload is a wake-up
signal, never the source of entitlements. Replay of the same event/body returns
200 without requeueing; first acceptance returns 202. Conflicting reuse returns
409. The existing five-minute HMAC timestamp tolerance and 64 KiB body limit
remain. No direct KV writes or public key endpoints in this phase.

The web root retains exact host and address allowlists. The only exception is
the exact POST path without query string; a file authorization override works
with the rewrite guard, and a dedicated wrapper independently checks host,
method, path and server SAPI. All account, billing-account and static routes
remain IP-protected. The dedicated entrypoint cannot invoke the account gate.
Do not trust client-supplied forwarding headers. Verify LiteSpeed and CDN
behavior before activating the callback.

## Local review and staging

- Run php -l on every changed PHP file; run
  scripts/test-test-account-runtime.php, scripts/test-billing-client.php,
  scripts/test-billing-subscription-projection.php and
  scripts/test-billing-account-view.php.
- Existing LOCAL fixture integration tests:
  scripts/test-billing-notification-inbox.php and
  scripts/test-billing-notification-worker.php (stop the LOCAL key sync worker
  first; creates and removes temporary LOCAL fixtures, never run in TEST).
- python3 -B scripts/test-build-test-stage.py; git diff --check; review and commit.
- Build with current exact IPv4/IPv6 allowlist into a new tiles-test-stage-v6.
  Manifest: test-accounts-3-billing-callback, 92 private files,
  11 account wrappers, 2 billing wrappers (account, notification).
- Back up existing TEST deployment; rsync dry-run, then private code first.
  Deploy public callback wrapper before changing the test root .htaccess
  (temporary 403 is expected). Do not use --delete. No secrets or vendor upload.
- Check that billing_notifications (migration 010) exists in the exact TEST DB
  and that existing migration history is complete. If missing, inspect migration
  status; do not apply migrations blindly. No schema change introduced here.

## Negative acceptance while disabled

Keep BILLING_CALLBACK_ENABLED=false. From SSH (not an allowlisted address):
the exact JSON POST must reach the disabled receiver (503). GET/HEAD/OPTIONS on
it, query strings, PATH_INFO, the main-domain alias, /, /assets/site.css,
/account/, /api/account/me.php and /api/billing/account.php must be forbidden
(or not found for nonexistent paths). Check both CDN and direct origin with
curl --resolve. Spoofed X-Forwarded-For and X-Real-IP must not grant access.
On the Mac, normal account and Billing access must continue. A 200 on any
protected external route or an unexpected status blocks activation.

## Enable only after passing the above checks

1. Confirm central APP_ENV=test, STRIPE_LIVE_MODE=false and app ID
   3dtilesnederland-test (not local). Existing notify.php cron stays in place.
2. On central billing TEST only, register callback:
   /opt/alt/php83/usr/bin/php scripts/manage-app.php set-callback 3dtilesnederland-test https://test.3dtilesnederland.nl/api/billing/notification.php
   This may produce a callback secret; store securely, never paste it into chat
   or Git. A retry may happen before the receiver is enabled.
3. In local .env.test only, set BILLING_CALLBACK_SECRET to the matching
   64-hex callback secret (not the billing client secret) and
   BILLING_CALLBACK_ENABLED=true. Keep existing TEST values. Upload privately
   to .env.test.upload, inspect non-secret fields only, chmod 600, back up
   and atomically replace server .env.test.
4. CLI read-only: scripts/check-test-billing-connection.php. External unsigned
   JSON POST now must return 401, never 2xx. Verify IP protections again.
5. Existing central pending notifications 56/57 should be delivered via the
   existing notifier (when due). Do not reset timestamps or attempts blindly.
   In central DB check application_id/status; in TEST site DB:
   SELECT status,COUNT(*) AS aantal FROM billing_notifications GROUP BY status;
   Central delivered means durably received, not necessarily processed.
6. On the site server, run manually:
   /opt/alt/php83/usr/bin/php /home/u310942610/private/3dtilesnederland.nl/test/app/scripts/process-test-billing-notifications.php
   Expect processed rows, retry=0, failed=0; verify actual inbox status and
   account subscription via read-only Admin/SQL. Repeat once: no reprocessing.
7. Only then add a separate Hostinger cron (e.g. every minute if permitted),
   using the exact private TEST worker and a private log path:
   /opt/alt/php83/usr/bin/php /home/u310942610/private/3dtilesnederland.nl/test/app/scripts/process-test-billing-notifications.php >> /home/u310942610/private/3dtilesnederland.nl/test/logs/billing-notifications.log 2>&1
   The worker is bounded (20 notices), has an environment-specific lock,
   validates central credentials, and retains existing retry/quarantine logic.
   Ensure private logs exist and arrange log retention.

## Functional acceptance and rollback

Use Stripe sandbox portal for the existing TEST subscription: schedule
cancellation, observe central delivery and site processing without clicking
Status verversen, and verify DATA stays active through the valid period.
Restore renewal in sandbox and repeat. Check failed/expired states separately;
no real payment, no production configuration. Confirm LOCAL application is
untouched and 3DCityTour callbacks still deliver. Admin stays read-only and
unchanged.

If any boundary fails: stop the new TEST cron, disable callback in .env.test,
clear only the central TEST app callback (this also clears its callback secret),
restore previous TEST .htaccess and wrapper deployment. Keep inbox and
notification history; do not delete subscriptions, customers or evidence.
If a delivery was already received, reconcile it before declaring rollback
complete. Do not clear the 3DCityTour callback or LOCAL application.
