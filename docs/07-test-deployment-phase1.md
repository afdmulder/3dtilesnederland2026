# TEST deployment — fase 1 (accounts)

Deze wijziging bereidt de eerste serverrelease voor, zonder de bestaande
WordPress-site, billing-service, Cloudflare, database of hostingbestanden te wijzigen.

## Veiligheidsgrenzen

- TEST is een afzonderlijke omgeving met uitsluitend fictieve accounts.
- Accountfuncties worden alleen in de bestaande LOCAL dev-server of in expliciet
  ingeschakelde hosted TEST aangeboden. PROD blijft geblokkeerd.
- Hosted TEST vereist de vast gegenereerde PHP-wrapper, een exact hostname,
  een expliciet toegestane client-IP en TEST_ACCOUNT_ENABLED=true. De webserver
  én de negen wrappers controleren de client-IP (REMOTE_ADDR). Geen zelf aangeleverde
  forwarding-headers vertrouwen. Test de afscherming via CDN en rechtstreeks,
  vanaf een toegestane én een niet-toegestane internetverbinding.
- Alleen negen accountwrappers worden publiek gemaakt. Google, billing en API-keybeheer
  worden in fase 1 niet aangeboden; hun LOCAL-functionaliteit blijft ongewijzigd.
- E-maillinks gebruiken een vaste LOCAL- of TEST-host, nooit de inkomende Host-header.
- MailRouting blijft in TEST alleen naar MAIL_REDIRECT_TO mailen.
- De staging builder zet geen .env, vendor, git-metadata, logs, testfixtures of source-SQL in de webroot.
- Noindex en IP-beperking zijn voor TEST; geen productie-implementatie.

## Installatie en lokale controle

1. Voer de bijgeleverde apply.py eerst met --dry-run uit vanuit de repo; dan zonder.
2. Controleer PHP-syntax van de gewijzigde bestanden en voer uit:

       php scripts/test-test-account-runtime.php
       php scripts/test-mail-routing.php
       cd frontend && npm test

3. Review de wijzigingen, test ook de bestaande LOCAL-accountflow en commit pas daarna.
4. Vanuit de repo, kies een nieuwe map buiten de repo:

       python3 scripts/build-test-stage.py --allow-ip <PUBLIC_IPV4> --dry-run --output ~/Downloads/tiles-test-stage

   Na een schone commit:

       python3 scripts/build-test-stage.py --allow-ip <PUBLIC_IPV4> --output ~/Downloads/tiles-test-stage

   Vervang <PUBLIC_IPV4> door je eigen exacte publieke IPv4; herhaal --allow-ip
   voor je IPv6. De builder vereist ten minste één IP en accepteert geen CIDR,
   hostnamen of private IP-adressen. De allowlist wordt niet in de Git-source
   vastgelegd; de gegenereerde .htaccess en wrappers bevatten dezelfde adressen.
   Bij wijziging van je publieke IP moet je deze bestanden opnieuw genereren.

   De builder voert npm ci --ignore-scripts en npm test uit. Hij maakt alleen een
   lokale stagingmap en weigert een bestaande outputmap. De manifest vermeldt de commit.

## Nog NIET via de builder uitvoeren

Na review van de stagingmap richten we op Hostinger private directories, Composer,
credentials, sessies en IP-toegangscontrole in. Pas na migraties, DB-identiteit en
HTTP-controles gaat de accountfunctionaliteit aan. De builder uploadt niets.

Beoogde paden:

- private/app -> /home/u310942610/private/3dtilesnederland.nl/test/app
- TEST-config -> /home/u310942610/private/3dtilesnederland.nl/test/.env.test
- sessions -> /home/u310942610/private/3dtilesnederland.nl/test/sessions
- public -> /home/u310942610/domains/3dtilesnederland.nl/public_html/test

De TEST-config is verplaatst naar de vaste, aparte private TEST-map; PROD-config
is niet gewijzigd. SERVER: PHP 8.3 via .htaccess en /opt/alt/php83/usr/bin/php voor CLI.
Composer-installatie in private/app met die PHP-versie, op de lockfile. Nooit
productiecredentials meenemen. DB_NAME moet u310942610_3dtiles_test zijn.
TEST_ACCOUNT_ENABLED=false tot toegangscontrole, TLS, PHP-extensies en schema zijn
bevestigd. MAIL_REDIRECT_TO vereist bij ingeschakelde mail. APP_DEBUG=false,
GOOGLE_AUTH_ENABLED=false, BILLING_ENABLED=false en BILLING_CALLBACK_ENABLED=false.

De bestaande TEST-map is een submap van de WordPress-webroot. De gegenereerde
.htaccess weigert een andere HTTP-host en niet-toegestane client-IP-adressen.
Controleer vóór activering: toegestane IP 200 op statische pagina, andere IP 403,
ook via CDN, direct origin en parent-domain/test/. Controleer dat een niet-toegestane
client met gespoofte X-Forwarded-For/X-Real-IP headers nog steeds 403 krijgt.
Test HTTP -> HTTPS en dat CDN geen accountresponses cachet.
Als een IP-check of de IP-identiteit achter de CDN niet klopt, laat accountfunctionaliteit
uit en publiceer geen applicatie totdat de toegangscontrole is hersteld.

Voor rollback bewaren we de bestaande .htaccess en default.php én de voorgaande
apprelease buiten de webroot. Geen --delete op de parent-site. De eerste upload
wordt pas na beoordeling van de stagingmap apart voorbereid. Bij fouten blijven
TEST_ACCOUNT_ENABLED=false en de bestaande website intact.

Fase 2: afzonderlijke review van billing, notification inbox/worker en API-key
sync/reconcile. De bestaande LOCAL-only blokkades daar blijven intact.
