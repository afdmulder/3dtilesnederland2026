# TEST Google-authenticatie (aanvulling fase 1)

De bestaande LOCAL-flow blijft ongewijzigd. Hosted TEST krijgt precies twee extra
publieke wrappers: google-login en google-callback. Account linking, billing en
API-keymanagement zijn niet publiek. Google-login gebruikt in TEST een JSON
start met verse CSRF en same-origin cookies; daarna top-level navigatie uitsluitend
naar de Google OAuth URL met de exacte TEST callback. Hierdoor hoeft het
Content-Security-Policy voor statische HTML niet te worden verruimd. De statuscheck
verbergt de Google-knop zolang Google uitgeschakeld/onbeschikbaar is. De bestaande
state/nonce/PKCE, 5-minutentransactie, identiteitvalidatie en sessie blijven gelijk.
Geen automatische accountfusie op e-mail. Google-login creëert een apart FREE-account
als het e-mailadres nog niet bestaat. Een bestaand lokaal e-mailadres vereist
expliciete linking, die in TEST nog niet is aangeboden.

## Controle en installatie

- Google Cloud project 3DTilesNederland, client TEST met exacte redirect
  https://test.3dtilesnederland.nl/api/account/google-callback.php. Geen secret in Git/chat.
- .env.test: APP_ENV=test, TEST_ACCOUNT_ENABLED=true, GOOGLE_AUTH_ENABLED=false
  tot deployment gecontroleerd is. Vul TEST client ID en secret in, plus de vaste redirect.
- Voer apply.py --dry-run uit en daarna zonder. PHP lint van gewijzigde PHP-bestanden,
  php scripts/test-test-account-runtime.php, php scripts/test-google-authentication.php,
  python3 -B scripts/test-build-test-stage.py en frontend npm test. Review, commit.
- Bouw een nieuwe stage met dezelfde actuele expliciete --allow-ip adressen en een
  nieuwe outputmap. Manifest: 11 publieke accountwrappers.
- Backup de huidige private bestanden en publieke release. Upload alleen de vijf
  gewijzigde private PHP-bestanden (config/google.php, lib/TestAccountRuntime.php,
  api/account/google-login.php, google-callback.php, google-link.php) en vervolgens
  de nieuwe public/ stage zonder --delete. Test met Google nog uit: JSON status 503,
  bestaande accountlogin werkt, Google-knop verborgen en externe IP 403.
- Activeer daarna uitsluitend GOOGLE_AUTH_ENABLED=true in lokale en server .env.test.
  Test status 200, Google-knop zichtbaar, POST zonder CSRF geweigerd, callback
  zonder state geweigerd, en echte login + herhaalde login (geen dubbel account).
  Google testgebruiker moet toegang hebben volgens de Google Cloud Audience-instelling.
- Controleer in UrbanPixels Admin het nieuwe FREE-account. Billing en API-keys
  blijven uitgeschakeld. Bij problemen flag terug op false; oude release bewaren.
