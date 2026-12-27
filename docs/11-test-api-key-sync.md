# TEST API-key synchronisatie — private CLI, stap 4A

Cloudflare-domeinen en namespaces zijn gescheiden en de LOCAL-key is op het TEST-domein geweigerd. De TEST-token en LOCAL-token zijn afzonderlijk gevalideerd. De eerste TEST-dataset buildings_nl is active/published; andere datasets zijn draft. Deze stap maakt uitsluitend de private TEST CLI worker beschikbaar; geen API-key dashboard, HTTP routes, cron of PROD-uitrol.

- LOCAL behoudt namespace fe8156715abd4e98adab85ab9eca8b20 en lock 3dtilesnederland:local:api-key-sync.
- TEST gebruikt uitsluitend namespace 7a7fbf3771a544ec8a757aac9d4d7901, DB u310942610_3dtiles_test en lock 3dtilesnederland:test:api-key-sync.
- TEST vereist expliciete private CLI-entrypoint, APP_ENV=test, MIGRATION_ENV=test, TEST_ACCOUNT_ENABLED=true, TEST_KEY_SYNC_ENABLED=true, exact account, namespace, API-domein en juiste database.
- Tokenrechten blijven accountbreed bij Cloudflare; applicatieguards vormen de extra begrenzing. Geen tokens of keys in output.
- .env.example heeft TEST_KEY_SYNC_ENABLED=false. De echte .env-bestanden worden niet aangeraakt door de installer. Stel de vlag alleen in op de echte serverconfig na deployment en review.
- TEST --check leest een willekeurige niet-bestaande hash, acquire/release TEST lock; geen queuejobs en geen KV-mutaties. Alleen check_ok en exit 0 zijn succes.
- De normale CLI-worker deelt de bestaande queue-implementatie; er is geen TEST reconciliatiecron in deze stap. Nog geen API-keybeheer via HTTP.
- Laat de LOCAL-syncworker werken zoals voorheen en raak de bestaande billing-cron niet aan.
- Na succesvolle publicatie en --check volgt de gecontroleerde lege queue-run; testgegevens en cron komen pas daarna.

## Testopdrachten MacBook

```bash
php scripts/test-api-key-runtime.php
php scripts/test-cloudflare-kv-service.php
php scripts/test-cloudflare-kv-not-found.php
python3 scripts/test-build-test-stage.py
php -l scripts/sync-test-api-keys.php
php -l scripts/sync-api-keys.php
php -l lib/ApiKeyRuntime.php
php -l lib/ApiKeySyncService.php
php -l lib/CloudflareKvService.php
git diff --check
```

Offline tests laden geen echte credentials en doen geen Cloudflare-aanroepen. De bestaande LOCAL-locktest is optioneel met expliciete LOCAL-selectie en alleen als de LOCAL-syncworker niet actief is. TEST-check uitsluitend na gecontroleerde private deployment, serverconfig en backup.


Na controle dat de LOCAL-lock vrij is: `MIGRATION_ENV=local php scripts/test-api-key-sync-lock.php`, `MIGRATION_ENV=local php scripts/test-api-key-sync-execution.php` en `MIGRATION_ENV=local php scripts/test-api-key-sync-inspection-errors.php` (tijdelijke tabellen, gesimuleerde transportlaag, geen echte KV-mutaties).
