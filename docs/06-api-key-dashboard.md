# API-keybeheer — LOCAL proefomgeving

De accountpagina gebruikt de bestaande API-key endpoints. De server blijft
verantwoordelijk voor accountscheiding, rechten, CSRF, quota, transacties,
vervaldatums en de synchronisatie-outbox. De account-ID komt uit het
geauthenticeerde billing-dashboard, niet uit een tekstveld. De frontend
geeft geen toegang op basis van een browserstatus alleen.

- Lijst, aanmaken, bijwerken, deactiveren, heractiveren en definitief intrekken.
- Originele sleutel alleen na aanmaken; niet in browseropslag of logs.
  Kopieer en bewaar deze veilig; verlaat het account niet voor het bewaren.
- Origins: exacte origin, inclusief protocol en eventuele poort; presets uit
  de bestaande API. Datasets: toegewezen codes, plus de op dat moment
  gepubliceerde en via het abonnement toegestane datasets. De uitbreiding
  van datasets/list.php retourneert geen storage prefixes of interne IDs.
- Het TEST-URL-sjabloon is altijd beschikbaar voor gekoppelde, nog
  beschikbare datasets. De volledige TEST-URL kan bij aanmaak worden
  gekopieerd of later door de bewaarde sleutel tijdelijk in te voeren.
  De invoer blijft in de browser, wordt bij kopiëren of sluiten gewist
  en gaat niet naar de API of browseropslag. De formaat- en prefixcontrole
  voorkomt typische plakfouten, maar verleent geen toegang; de Worker
  valideert de werkelijke sleutel. Route: /v1/{APIKEY}/{dataset}/{entrypoint}.
  Volledige URLs zijn credentials: niet publiceren of loggen.
- Datasetnamen en informatie-links worden bij de build afgeleid uit de
  Markdown-bestanden in frontend/content/datasets. De API blijft bepalend
  voor daadwerkelijke beschikbare datasets; onbekende codes vallen terug
  op hun code en de algemene documentatie.
- Syncversies gelijk betekent dat de wijziging gesynchroniseerd is volgens de
  lokale administratie; dit is geen garantie van wereldwijde KV-propagatie.
- Vervaldatum is optioneel en expliciet UTC. Ook zonder eigen vervaldatum
  is geldige abonnementstoegang vereist.
- Een ingetrokken key blijft in de lijst, maar telt niet mee voor het quotum.

## Acceptatie LOCAL

Start de bestaande frontend met npm run dev; open Mijn account en gebruik
een testgebruiker met DATA. Maak één testkey, kopieer hem veilig, voeg een
origin (bijv. Sandcastle) en één gepubliceerde dataset toe. Laat de bestaande
LOCAL sync-worker tegen Cloudflare TEST uitvoeren:

    MIGRATION_ENV=local php scripts/sync-api-keys.php

Controleer eerst dat de CLI-configuratie naar LOCAL / TEST KV verwijst.
Ververs de API-keylijst; controleer daarna de dataset in de TEST-viewer
vanaf de exacte toegestane origin. Test ook deactiveren, heractiveren en
definitief intrekken, met synchronisatie na elke statuswijziging. Wacht zo
nodig op KV-propagatie. Geen PROD-test of deploy in deze stap.

## Tests

    cd frontend && npm test

De JavaScript-contracttests gebruiken gesimuleerde serverresponses. Herhaal
de bestaande LOCAL PHP HTTP-tests (zie docs/04-api-key-management.md) tegen
de werkelijk draaiende backend om het servercontract te verifiëren.
