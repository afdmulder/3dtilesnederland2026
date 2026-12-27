# Hosted TEST API-keybeheer — fase 4B

Basis: commit 6630b6d (private TEST-synchronisatie, fase 4A). Dit pakket maakt de bestaande API-keyservices gecontroleerd beschikbaar in hosted TEST. Geen productie- of LOCAL-infrastructuurwijziging, nieuwe database-migratie of nieuwe Cloudflare-worker.

## Beveiliging en schakelaars

- TEST HTTP vereist exact test.3dtilesnederland.nl, ondersteunde web-SAPI, de vertrouwde wrapper, TEST_ACCOUNT_ENABLED=true, TEST_API_KEYS_ENABLED=true en TEST_KEY_SYNC_ENABLED=true.
- De 13 expliciete wrappers vereisen server-REMOTE_ADDR op de bestaande IPv4/IPv6-allowlist en het exacte pad (queryparameters zijn toegestaan). Geen extra IP-uitzondering. Geen publieke syncscripts. Alle andere keypaths zijn uitgesloten.
- Backend valideert geconfigureerde TEST-database, Cloudflare account-ID, TEST KV-namespace, TEST API-domein, niet-leeg token en werkelijke SELECT DATABASE(). HTTP opent geen Cloudflare KV-service; bestaande transacties schrijven de SQL-wachtrij. De actieve TEST CLI-worker verwerkt die.
- Bestaande sessie-, CSRF-, lidmaatschap-, owner-, status-, quotum- en DATA-entitlementcontroles blijven van toepassing. Read-only metadata en intrekken van bestaande keys zijn ook bij verlies van DATA mogelijk; creëren/toegang uitbreiden niet.
- Het account-billingantwoord levert alleen een boolean api_key_management_available naast bestaande abonnementsvelden. Geen geheimen of Cloudflare-configuratie worden geretourneerd. Hosted TEST toont het beheerpaneel uitsluitend bij expliciete boolean true; oude antwoorden, false of een mislukte status/refresh laten het paneel gesloten. Geen onbevestigde DATA-toegang.
- TEST_API_KEYS_ENABLED=false is de veilige default. Het echte serverbestand .env.test wordt niet door de installer gewijzigd. Afwezig is ook uit. LOCAL blijft de bestaande cli-server-route gebruiken.
- Bestaande .htaccess, account- en billing-wrappers zijn ongewijzigd; alleen de exacte HMAC-billingcallback behoudt de IP-uitzondering. De billing- en key-sync-crons blijven ongewijzigd.

## Tests vóór commit (MacBook)

```bash
php -l lib/ApiKeyWebRuntime.php
php -l lib/ApiKeyRequest.php
php -l lib/BillingAccountRequest.php
php -l scripts/test-api-key-web-runtime.php
php scripts/test-api-key-web-runtime.php
php scripts/test-api-key-runtime.php
php scripts/test-billing-account-view.php
python3 scripts/test-build-test-stage.py
(cd frontend && npm test)
git diff --check
```

Offline tests gebruiken synthetische waarden en doen geen Cloudflare-calls. Het pakket bevat geen echte secrets. Voor LOCAL HTTP-regressions, zorg eerst dat LOCAL-sync niet gelijktijdig draait: de bestaande fixtures creëren en verwijderen tijdelijk database-/queuegegevens. Start een aparte LOCAL dev-server op 127.0.0.1:8080 en voer MIGRATION_ENV=local php scripts/test-api-key-http.php en MIGRATION_ENV=local php scripts/test-api-key-access-http.php uit. Stop daarna de tijdelijke dev-server.

## Gecontroleerde TEST-deployment (na review)

1. Commit en push; build stage v8 met de bestaande, gecontroleerde publieke client-IP-adressen. Manifest: test-accounts-4-key-management; 96 private source files, 33 statische bestanden, 11 account-, 2 billing- en 13 key-routes.
2. Maak backups van private lib/ApiKeyRequest.php en lib/BillingAccountRequest.php, eventuele reeds bestaande lib/ApiKeyWebRuntime.php, public account/index.html, public assets/account.js, billing-account.js, billing-account-client.mjs en key-account.js, en eventuele bestaande public api/keys/. Controleer dat de huidige .htaccess overeenkomt met de stage-allowlist als die gelijk is; in deze stap geen vervanging van .htaccess, account- of billing-wrappers. Nooit rsync --delete.
3. Deploy eerst de drie private lib-bestanden, nieuwe runtime eerst; lint op Hostinger. Daarna uitsluitend de 13 publieke key-wrappers en genoemde vijf publieke frontendbestanden. Geen .env, vendor, scripts, bestaande cronjob of database-migraties uploaden/overschrijven. De nieuwe TEST_API_KEYS_ENABLED vlag blijft afwezig of false.
4. Met vlag false: toegestaan IP/exact host naar GET /api/keys/list.php?account_id=1 geeft 503 API_KEYS_UNAVAILABLE. Alle niet-toegestane IP's moeten 403 krijgen; afwijkende host en aliassen worden geweigerd. Key-wrappers met verkeerd pad moeten geweigerd worden. Controleer bestaande billing en accountlogin; keypaneel blijft verborgen. Signed billingcallback blijft ongewijzigd.
5. Zet pas na controle TEST_API_KEYS_ENABLED=true op Hostinger met aparte configuratiebackup. Verifieer vanaf toegestaan IP zonder sessie 401, met geldige login andere account 403, POST zonder geldige CSRF 403. Controleer FREE en DATA accountpagina, met een testaccount waarvoor DATA bevestigd is.
6. Maak één TEST-key aan, bewaar de originele key veilig (nooit delen in chat of logs), wijs buildings_nl en een expliciete origin toe. Controleer sync_version=synced_version, queue en cronlog (geen hash/raw key tonen). Bewijs TEST 200 / LOCAL 401 voor de TEST-key, bestaande LOCAL-key 200 / TEST 401, foute/ontbrekende origin 403, subtree en glb 200, niet toegewezen dataset 403, disable/re-enable/revoke. Houd rekening met KV-caching; geen directe wereldwijde propagatie claimen. Test in viewer. Niet op PROD.
7. Rollback: zet TEST_API_KEYS_ENABLED=false; herstel zo nodig gebackupte bestanden en verwijder uitsluitend de 13 nieuw toegevoegde wrappers. Laat de private syncworker draaien om reeds geaccepteerde writes of intrekkingen af te werken. Vlag is geen intrekking van reeds gesynchroniseerde API-keys; revoke die eerst via de geautoriseerde flow indien nodig.

Dit is een TEST-acceptatiestap, geen commerciële release. Reconciliatiecron, werkelijke entitlement-expiratie en productiehardening blijven apart.
