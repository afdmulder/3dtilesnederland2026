# 3DTilesNederland — fase 4: API-keymanagement

**Datum:** 17 december 2026 (bijgewerkt 20 december 2026)
**Status:** implementatie in uitvoering; stappen 63–69 technisch afgerond in LOCAL/Cloudflare TEST. Formele acceptatie van fase 4 open.
**Uitgangspunt:** fase 3 geaccepteerd voor LOCAL, commit `fbd56fb`. Productieacceptatie is nog niet uitgevoerd.

## Omgevingsscheiding — 27 december 2026

De oude ontwikkelinfrastructuur heet nu LOCAL. Historische verwijzingen naar Cloudflare TEST hieronder beschrijven de situatie vóór deze wijziging.

| Onderdeel | LOCAL (bestaand) | TEST (inrichting) |
|---|---|---|
| Worker | `3dtilesnederland-api-local` | `3dtilesnederland-api-test` (nog aan te maken) |
| Domein | `api-local.3dtiles.nl` | `api-test.3dtiles.nl` (tijdelijk nog op LOCAL) |
| KV | `3dtilesnederland-api-keys-local` | `3dtilesnederland-api-keys-test` (nieuw, leeg) |
| R2 | `3dtilesnederland-test` | `3dtilesnederland-test` (gedeelde datasetopslag) |

De LOCAL-namespace behoudt ID `fe8156715abd4e98adab85ab9eca8b20`. De TEST-namespace heeft een andere ID. Kopieer geen keys tussen namespaces. API_KEYS en TILESETS_BUCKET blijven dezelfde bindingnamen. De PHP-synchronisatie blijft voorlopig exclusief LOCAL. Gebruik `TILESETS_API_BASE_URL=https://api-local.3dtiles.nl` in .env; .env.test behoudt het TEST-domein. De bestaande Worker-code is ongewijzigd.

Migreer eerst alle LOCAL-verwijzingen (inclusief opgeslagen viewerlagen), verifieer de bestaande key op LOCAL en maak pas daarna de nieuwe TEST Worker met de nieuwe KV-binding en de gedeelde private R2-bucket. Vergelijk de actieve LOCAL-code met worker.js voordat je de TEST Worker deployt. Verplaats het TEST-domein pas nadat de bindings en beveiligingsinstellingen zijn gecontroleerd. De live key-isolatie moet daarna afzonderlijk worden getest. PROD blijft ongemoeid.



## 1. Doel en scope

Klanten kunnen zelfstandig API-keys beheren voor toegang tot commerciële 3D Tiles. MariaDB is de bron van waarheid; Cloudflare Workers KV bevat de effectieve toegangsrechten. De Worker levert bestanden uit private R2-opslag zonder databasequery per tile-request.

De eerste commerciële versie richt zich op persoonlijke accounts en één betaald abonnement. Organisatiebeheer, Stripe-integratie, uitgebreide statistieken, klantportaal en landelijke publicatie volgen in latere fasen.

## 2. Commercieel model

| Eigenschap | DEMO | FREE | DATA |
|---|---|---|---|
| Prijs per maand | Gratis | € 0 | € 5 |
| Registratie | Nee | Ja | Ja |
| Publieke documentatie en demo's | Ja | Ja | Ja |
| Klantportaal (fase 7) | Nee | Ja | Ja |
| Landelijke datasets | Nee | Nee | Ja |
| Eigen API-keys | 0 | 0 | 5 |
| Origins per key | n.v.t. | n.v.t. | 10 |

DEMO is een publieke route, geen afzonderlijk abonnementsplan. MariaDB behoudt FREE en DATA. Nieuwe gebruikers krijgen automatisch een persoonlijk FREE-account. DATA omvat buildings_nl, trees_nl, streetlights_nl en forests_nl. Gebruikstatistieken volgen in fase 6.

## 3. Architectuur

```mermaid
flowchart LR
    P[Klantportaal] --> A[PHP beheer-API]
    A --> D[MariaDB]
    D --> Q[Transactionele synchronisatiequeue]
    Q --> S[PHP synchronisatieproces]
    S --> K[Workers KV]
    C[3D-client] --> W[Cloudflare Worker]
    W --> K
    W --> R[Private R2]
```

Bestaande authenticatie, AccountService, sessiebeveiliging, UUID-generatie en AuditLog worden hergebruikt. Beheerendpoints gebruiken AuthSession en CSRF-controle voor wijzigingen. Accountrechten en limieten worden bij mutaties transactioneel gecontroleerd. Tile-requests gebruiken geen gebruikerssessie.

## 4. Accountautorisatie

| Handeling | Owner | Editor | Viewer |
|---|---|---|---|
| API-keymetadata bekijken | Ja | Ja | Ja |
| API-key aanmaken of wijzigen | Ja | Nee | Nee |
| Origins en datasetrechten beheren | Ja | Nee | Nee |
| Deactiveren, heractiveren, intrekken | Ja | Nee | Nee |
| Abonnement beheren (latere fase) | Ja | Nee | Nee |

Alle beheerhandelingen vereisen een geldige sessie en passend accountlidmaatschap. Een key behoort toe aan het account, niet aan de maker. Geen toegang tot keys van andere accounts. De originele key is uitsluitend zichtbaar bij aanmaken; de hash wordt niet aan klanten geretourneerd.

Een geschorste gebruiker verliest beheerrechten. Bij schorsing of verwijdering van een account worden alle effectieve keyrechten geblokkeerd. Schorsing van de eigenaar van een persoonlijk account blokkeert ook de effectieve API-toegang. Voor organisaties leidt schorsing van een individueel lid niet automatisch tot blokkering van alle organisatiekeys.

## 5. Abonnementsautorisatie

API-toegang vereist een actief account, een actief plan met API-toegang en een geldig abonnement. Voor fase 4 geldt als implementatievoorstel: status active of trialing, binnen een geldige abonnementsperiode; overige statussen geven geen commerciële toegang. Stripe-statusovergangen worden in fase 5 nader uitgewerkt.

Opzegging tegen het einde van de betaalde periode beëindigt toegang pas aan het einde van die periode. Effectieve vervaldatum is de vroegste van de keyvervaldatum (indien ingesteld) en het einde van de abonnementsperiode. Gebruik UTC.

Actieve en inactieve keys tellen mee voor de limiet van vijf; revoked keys niet. Maximaal tien origins per key. Limieten moeten ook bij gelijktijdige aanvragen worden afgedwongen. Datasetrechten mogen nooit ruimer zijn dan de planrechten. Alleen actieve datasets met een gepubliceerde actuele versie komen in aanmerking. Bij wijzigingen in effectieve rechten worden betrokken keys opnieuw gesynchroniseerd. Gedrag bij toekomstige planverlagingen wordt vóór implementatie daarvan nader vastgesteld.

## 6. API-keygeneratie en opslag

- 16 cryptografisch willekeurige bytes, base64url zonder padding: 22 tekens.
- SHA-256 als 64 lowercase hex tekens; alleen hash en prefix (eerste acht tekens) persistent opslaan.
- Unieke hash, UUID als publieke beheeridentificatie.
- Status active, inactive of revoked; revoked is definitief.
- Geen originele keys in database, auditlog, foutmeldingen of synchronisatiequeue.
- Originele key eenmaal tonen via een niet-cachebare response.
- Origins exact vergelijken na consistente validatie en normalisatie; geen wildcards, paden, querystrings of fragmenten. HTTP voor lokale ontwikkeling expliciet begrenzen.

## 7. Cloudflare en datasetpaden

Bestaande TEST Worker: `3dtilesnederland-api-test`, domein `api-test.3dtiles.nl`, private bucket `3dtilesnederland-test`, bindings `TILESETS_BUCKET` en `API_KEYS`. Bestaande 3DCityTour-buckets en `data.3dtiles.nl` blijven ongemoeid.

Voorgestelde Worker-versie: v0.3.0; publiek API-pad blijft v1.

Toekomstige productie-URL's (nog niet ingericht):

```text
https://api.3dtiles.nl/demo/ommoord/tileset.json
https://api.3dtiles.nl/v1/<API_KEY>/buildings_nl/current/tileset.json
https://api.3dtiles.nl/v1/<API_KEY>/trees_nl/current/tileset.json
https://api.3dtiles.nl/v1/<API_KEY>/streetlights_nl/current/tileset.json
https://api.3dtiles.nl/v1/<API_KEY>/forests_nl/current/tileset.json
```

DEMO vereist geen key of registratie. De Worker mag uitsluitend expliciet toegestane bestanden onder een afzonderlijk demoprefix leveren. R2 blijft private. Commerciële toegang wordt beperkt tot gepubliceerde current-paden. De bestaande Ommoord-teststructuur heeft geen current-prefix; vóór wijziging wordt een expliciete testmigratie of testuitzondering gekozen. Geen publieke toegang tot historische, ongepubliceerde of commerciële bestanden via de demoroute. Test padnormalisatie en relatieve tile-URI's.

Behoud GET, HEAD en OPTIONS en bestaande statuscodes voor v1. Controleer CORS-headers na R2-metadata. Voor commerciële requests voorlopig no-store. Demo-cachebeleid en bescherming tegen excessief gebruik worden vóór publieke beschikbaarstelling vastgesteld. Byte ranges alleen implementeren indien nodig.

De repositoryversie van Worker v0.2.0 is een reconstructie. Vergelijk deze met de actieve TEST-deployment vóór een nieuwe deployment.

## 8. KV-structuur en synchronisatie

KV Key = SHA-256-hash. Gerealiseerde Value (fictief voorbeeld; stap 69):

```json
{
  "account_id": 5,
  "api_key_id": "550e8400-e29b-41d4-a716-446655440000",
  "active": true,
  "allowed_origins": ["https://sandcastle.cesium.com"],
  "allowed_datasets": ["buildings_nl"],
  "expires_at": "2027-01-31T23:59:59Z",
  "sync_version": 1
}
```

Geen originele key, Stripe-gegevens of onnodige persoonsgegevens in KV. De bestaande POC gebruikt user_id en name; deze zijn niet nodig voor Worker-autorisatie. Migratiecompatibiliteit wordt getest.

Gebruik de bestaande api_key_sync_queue en sync_version/synced_version. Wijzigingen en enqueue gebeuren in dezelfde MariaDB-transactie. Een afzonderlijk PHP-proces schrijft effectieve rechten via een beperkt Cloudflare REST API-token. Token uitsluitend server-side, gescheiden per omgeving.

Voorzie retries, backoff, herstel van vastgelopen verwerking, superseded-versies en reconciliatie. Voorkom oudere writes na nieuwere writes door geserialiseerde verwerking en versiecontrole; sync_version alleen biedt die garantie niet. Markeer synchronisatie pas na bevestigde KV-write. KV-propagatie is eventual consistent en kent geen gegarandeerde onmiddellijke wereldwijde blokkering. Reeds gedownloade data kan niet worden teruggenomen.

## 9. Database en PHP-componenten

De beoordeelde migraties 001–009, seeds en admin views bieden vooralsnog voldoende structuur. Geen nieuwe migratie vastgesteld. Admin views dienen monitoring, niet autorisatie. De beoordeling is gebaseerd op broncode, niet op een nieuwe live databaseschema-audit.

Voorgestelde services:

| Bestand | Verantwoordelijkheid |
|---|---|
| lib/ApiKeyGenerator.php | Keygeneratie en hashing |
| lib/AccountAuthorization.php | Accountlidmaatschap en rollen |
| lib/SubscriptionService.php | Effectieve planrechten en limieten |
| lib/ApiKeyService.php | Keybeheer en transactionele wijzigingen |
| lib/OriginValidator.php | Originvalidatie |
| lib/CloudflareKvService.php | Cloudflare REST API |
| lib/ApiKeySyncService.php | Queueverwerking en synchronisatie |

Exacte interfaces en endpointnamen worden per implementatiestap bepaald. AuditLog wordt hergebruikt voor keywijzigingen en relevante synchronisatiegebeurtenissen, zonder geheimen.

## 10. Implementatieplan

| Stap | Werkzaamheden | Status |
|---|---|---|
| 63 | Inventarisatie en technische aanpak | Afgerond (`b31edd4`) |
| 64 | API-keygeneratie en veilige opslag | Generator afgerond (`74f712a`); persistente opslag gerealiseerd in stap 66 |
| 65 | Account- en abonnementsautorisatie | Technisch afgerond in LOCAL (`ae22a69`) |
| 66 | API-keyservice en beheerendpoints | Technisch afgerond in LOCAL |
| 67 | Origin- en datasetrechten | Technisch afgerond in LOCAL (`a12e876`) |
| 68 | Cloudflare KV-integratie | Technisch afgerond in LOCAL/Cloudflare TEST (`a63bbe9`) |
| 69 | Synchronisatie, retries en reconciliatie | Technisch afgerond in LOCAL/Cloudflare TEST; commit volgt |
| 70 | Worker v0.3.0, DEMO-route en intrekken keys | Open |
| 71 | Integratie- en beveiligingstests | Open |
| 72 | Documentatie en formele acceptatie | Open |

Ontwikkel eerst in LOCAL, met beheerendpoints voorlopig uitsluitend beschikbaar via de LOCAL PHP-server. Cloudflare-integratietests uitsluitend tegen TEST. Gebruik tijdelijke testaccounts en administratief toegekende DATA-abonnementen, zonder Stripe. Geen PROD-wijzigingen. Kleine controleerbare stappen, Engelse codecomments en bestaande codeconventies.

## 11. Test- en acceptatiecriteria

- Keyformaat, hashing, unieke opslag, eenmalige weergave en geen secret leakage.
- Authenticatie, CSRF, accountisolatie en owner-only mutaties.
- FREE weigering, DATA-toegang, quota inclusief gelijktijdige aanvragen, dataset- en originvalidatie.
- Deactivering, heractivering, definitieve intrekking, account- en abonnementsblokkering.
- Transactionele queue, foutafhandeling, retries, versievolgorde en reconciliatie.
- Worker: toegestane en verboden origins/datasets, onbekende keys, expiry, GET/HEAD/OPTIONS, 404/405, metadata en padnormalisatie.
- DEMO zonder key; geen toegang tot commerciële bestanden via demo.
- Rendering in 3DCityTour en Cesium Sandcastle; regressie van bestaande authenticatie.
- Bestaande read-only smoke tests gescheiden houden van muterende integratietests.

De implementatieverslagen hieronder bevatten de testresultaten per stap. Formele acceptatie volgt bij stap 72; productieacceptatie blijft afzonderlijk.

## 12. Beperkingen en vervolg

Browserkeys zijn zichtbaar; Origin is buiten de browser na te bootsen. Hashing beschermt opgeslagen keys, niet de key in de request-URL. Controleer Cloudflare requestlogging vóór deployment en vermijd opslag van volledige URL's met keys. Roteer gelekte keys door een nieuwe key aan te maken en de oude in te trekken.

Stripe volgt in fase 5; statistieken, quota op dataverbruik, caching en verdere abuse controls in fase 6; klantportaal in fase 7; landelijke datasets en volledige demopublicatie in fase 8; productie-inrichting in fase 9. Passende abuse controls en loggingcontrole zijn voorwaarden voor publieke productie, geen optionele nazorg.

## 13. Referenties

- `docs/01-cloudflare-infrastructure.md`
- `docs/03-authentication.md`
- `cloudflare/worker.js`, `cloudflare/kv-example.json`, `cloudflare/test-api.sh`, `cloudflare/CHANGELOG.md`
- `database/migrations/001_initial_schema.sql` t/m `009` en bijbehorende seeds

---

## Implementatieverslag stap 64 — API-keygeneratie

**Datum:** 17 december 2026

**Status:** implementatie en zelfstandige tests succesvol afgerond in LOCAL.

### Gerealiseerde componenten

- `lib/ApiKeyGenerator.php`
- `scripts/test-api-key-generator.php`

### Technische specificaties

- Cryptografisch veilige generatie via PHP `random_bytes(16)`.
- 128 bits oorspronkelijke entropie.
- Base64url-encoding zonder padding.
- API-keylengte van 22 tekens.
- SHA-256-hash van 64 lowercase hexadecimale tekens.
- Keyprefix van 8 tekens.
- Formaatvalidatie compatibel met Cloudflare Worker v0.2.0.
- Geen afhankelijkheden van MariaDB of Cloudflare.

### Testresultaten

| Controle | Resultaat |
|---|---:|
| Resultaatstructuur en keyformaat | 6/6 |
| SHA-256 hashing | 5/5 |
| Keyprefix | 2/2 |
| Toegestane tekens | 5/5 |
| Ongeldige invoer en exceptions | 24/24 |
| Grootschalige generatietest | 5/5 |
| Totaal | 47/47 |
| Gegenereerde keys in batchtest | 10.000 |
| Dubbele keys | 0 |
| Dubbele hashes | 0 |
| Uitvoeringstijd batchtest | 0,0131 seconden |

Beide PHP-bestanden hebben de syntaxcontrole succesvol doorstaan.

### Acceptatie en beperkingen

De API-keygenerator is functioneel geaccepteerd binnen de geteste scope.

De uniciteitstest is geen zelfstandig bewijs van cryptografische willekeur. Hiervoor wordt vertrouwd op PHP `random_bytes()`.

Persistente opslag, eenmalige uitlevering aan de klant, accountautorisatie en Cloudflare KV-synchronisatie worden in volgende implementatiestappen gerealiseerd en getest.

Geen wijzigingen aan MariaDB, Cloudflare of productieomgevingen uitgevoerd.


---

## Implementatieverslag stap 65 — Account- en abonnementsautorisatie

**Datum:** 17 december 2026

**Status:** implementatie, regressietests, geïntegreerde tests en concurrencytests succesvol afgerond in LOCAL.

### Gerealiseerde componenten

| Bestand | Verantwoordelijkheid |
|---|---|
| lib/AccountAuthorization.php | Accountlidmaatschap, rollen en sessieversie |
| lib/SubscriptionService.php | Abonnementsautorisatie, limieten en datasetrechten |
| scripts/test-account-authorization.php | Zelfstandige accountautorisatietests |
| scripts/test-subscription-service.php | Zelfstandige abonnementsautorisatietests |
| scripts/test-integrated-authorization.php | Geïntegreerde autorisatietests |
| scripts/test-authorization-concurrency.php | Gelijktijdige autorisatietransacties |

### Accountautorisatie

AccountAuthorization biedt de volgende publieke methoden:

- requireMember()
- requireOwner()

Autorisatie vereist:

- Een bestaande, actieve gebruiker.
- Een geverifieerd e-mailadres.
- Een geldige sessieversie indien deze wordt meegegeven.
- Een bestaand, actief account.
- Een geldig accountlidmaatschap.
- De owner-rol voor beheerhandelingen.

Owners, editors en viewers kunnen accountmetadata raadplegen.
Uitsluitend owners mogen API-keys beheren.

Toegang tot accounts waarvan de gebruiker geen lid is, wordt geweigerd.

Toekomstige beheerendpoints moeten de sessieversie uit AuthSession gebruiken en mogen deze niet vertrouwen vanuit clientinvoer.

### Abonnementsautorisatie

SubscriptionService biedt de volgende publieke methoden:

- getSubscription()
- requireApiAccess()
- getEntitledDatasets()
- getAvailableDatasets()

Effectieve commerciële API-toegang vereist:

- Een actief account.
- Een actief abonnementsplan.
- Een plan met ingeschakelde API-toegang.
- Abonnementsstatus active of trialing.
- Een geldige abonnementsperiode in UTC.
- Voor persoonlijke accounts: precies één actieve, geverifieerde owner.

De abonnementsperiode moet zijn begonnen en mag nog niet zijn verstreken.

Opzegging tegen het einde van de abonnementsperiode behoudt toegang gedurende de resterende geldige periode.

Schorsing van een persoonlijke owner blokkeert de effectieve API-toegang. Schorsing van een individueel organisatielid blokkeert diens beheerrechten, maar niet automatisch de API-toegang van de organisatie.

Abonnementsstatussen en eventuele betalingsachterstanden worden bij de Stripe-integratie in fase 5 nader uitgewerkt.

### Abonnementsplannen en limieten

De bestaande LOCAL-seedgegevens zijn gecontroleerd.

| Eigenschap | FREE | DATA |
|---|---:|---:|
| Maandprijs | EUR 0,00 | EUR 5,00 |
| API-toegang | Nee | Ja |
| Maximaal aantal API-keys | 0 | 5 |
| Maximaal aantal origins per key | 0 | 10 |
| Datasetrechten | 0 | 4 |

Limieten worden dynamisch uit subscription_plans gelezen en zijn niet hardcoded in de services.

Daadwerkelijke afdwinging van het aantal API-keys en origins volgt bij implementatie van de betreffende beheerservices.

### Datasetrechten

Er wordt onderscheid gemaakt tussen:

- Entitled datasets: datasets waarop het abonnementsplan recht geeft.
- Available datasets: datasets die daadwerkelijk voor levering in aanmerking komen.

Een beschikbare dataset moet actief zijn en beschikken over een gepubliceerde actuele versie.

Het DATA-plan omvat:

- buildings_nl
- trees_nl
- streetlights_nl
- forests_nl

Tijdens de LOCAL-controle waren alle vier datasets en hun actuele versies nog in draft-status.

Daarom retourneerde het DATA-plan vier datasetrechten en nul beschikbare datasets.

De beschikbaarheidscontrole betreft de databasestatus en controleert nog niet de aanwezigheid van bestanden in R2.

### Transactionele autorisatie en locking

AccountAuthorization en SubscriptionService ondersteunen transactionele autorisatie.

Bij locking is een actieve PDO-transactie verplicht. De aanroepende service is verantwoordelijk voor commit en rollback.

De vergrendelingsstrategie is gericht op:

- Gebruikersvergrendeling vóór accountvergrendeling.
- Exclusieve vergrendeling van het betrokken account.
- Exclusieve vergrendeling van het betrokken abonnement.
- Gedeelde vergrendeling van abonnementsplannen.
- Hercontrole van het persoonlijke owner-lidmaatschap.
- Gedeelde vergrendeling bij transactionele datasetcontroles.

Voor toekomstige API-keymutaties wordt eerst de accountautorisatie uitgevoerd, gevolgd door de abonnementsautorisatie binnen dezelfde transactie.

Zelfstandige transactionele abonnementsautorisatie voor persoonlijke accounts vergrendelt eerst de owner.

Nieuwe services moeten dezelfde vergrendelingsstrategie respecteren. Vooral wijzigingen in accountlidmaatschappen en gebruikersstatus vereisen aandacht voor een consistente lockvolgorde.

Cloudflare-aanroepen worden niet uitgevoerd binnen deze databasetransacties.

De LOCAL-database gebruikt READ-COMMITTED als transaction isolation level.

### Zelfstandige en geïntegreerde tests

| Testscript | Geslaagd | Mislukt |
|---|---:|---:|
| test-account-authorization.php | 39 | 0 |
| test-subscription-service.php | 64 | 0 |
| test-integrated-authorization.php | 35 | 0 |
| test-authorization-concurrency.php | 23 | 0 |
| Totaal stap 65 | 161 | 0 |

De zelfstandige en geïntegreerde tests omvatten onder andere:

- Accountlidmaatschap en owner-only beheer.
- Accountisolatie.
- Gebruikersstatus en e-mailverificatie.
- Sessieversie en permanente sessie-invalidatie.
- FREE- en DATA-abonnementsautorisatie.
- Abonnementsstatussen en geldigheidsperioden.
- Dynamische abonnementsgrenzen.
- Persoonlijke accounts en organisaties.
- Datasetrechten en publicatiestatus.
- Schorsing en heractivering.
- Transactionele samenwerking met UserStatusService.
- Rollback en verwijdering van tijdelijke records.

Alle tijdelijke records uit de zelfstandige en geïntegreerde tests zijn succesvol teruggedraaid.

### Concurrencytests

De concurrencytests gebruiken onafhankelijke PHP-processen met afzonderlijke PDO-verbindingen.

| Scenario | Resultaat |
|---|---|
| A - Gelijktijdige autorisatie van hetzelfde account | Geslaagd |
| B - Gelijktijdige autorisatie van verschillende DATA-accounts | Geslaagd |
| C - Autorisatie tijdens definitieve schorsing | Geslaagd |
| D - Autorisatie tijdens teruggedraaide schorsing | Geslaagd |

De tests bevestigen binnen de geteste scenario's:

- Autorisatie wacht op conflicterende vergrendelingen.
- Verschillende DATA-accounts kunnen gelijktijdig worden geautoriseerd.
- Het gedeelde DATA-plan veroorzaakt in het geteste scenario geen exclusieve blokkade.
- Een gecommitteerde schorsing leidt tot weigering van API-toegang.
- Een teruggedraaide schorsing behoudt API-toegang.
- Geen workerfouten of deadlocks waargenomen.
- Alle negen gecommitteerde tijdelijke testrecords zijn verwijderd.

Alle vier scenario's en alle 23 testcontroles zijn geslaagd.

### Cumulatieve testresultaten fase 4

| Component | Resultaat |
|---|---:|
| ApiKeyGenerator | 47/47 |
| AccountAuthorization | 39/39 |
| SubscriptionService | 64/64 |
| IntegratedAuthorization | 35/35 |
| AuthorizationConcurrency | 23/23 |
| Totaal | 208/208 |

### Database en infrastructuur

- Uitsluitend LOCAL gebruikt.
- Geen nieuwe databasemigraties.
- Geen wijzigingen aan bestaande abonnementsplannen.
- Geen wijzigingen aan bestaande datasets.
- Geen wijzigingen aan bestaande authenticatieservices.
- Geen Cloudflare-aanroepen.
- Geen wijzigingen aan TEST of PROD.

Tijdelijke testrecords kunnen AUTO_INCREMENT-tellers verhogen.

### Acceptatie en beperkingen

Stap 65 is technisch geaccepteerd binnen de geteste LOCAL-scope.

De gerichte concurrencytests zijn geen formeel bewijs dat alle mogelijke deadlocks uitgesloten zijn.

Toekomstige muterende services moeten de afgesproken lockvolgorde respecteren en voorzien in correcte transactionele foutafhandeling.

De volgende onderdelen zijn nog niet geïmplementeerd of geaccepteerd:

- Persistente opslag van API-keys.
- Daadwerkelijke API-keymutaties.
- Afdwinging van API-keyquota bij gelijktijdige aanvragen.
- Originvalidatie en originquota.
- API-keybeheerendpoints en bijbehorende HTTP-beveiliging.
- Cloudflare KV-synchronisatie.
- Effectieve blokkering van tile-requests via de Worker.
- Stripe-integratie.
- TEST- en productieacceptatie.

Deze onderdelen volgen in de resterende implementatiestappen.

### Vervolg

Stap 66 - API-keyservice en beheerendpoints.

De gerealiseerde ApiKeyGenerator, AccountAuthorization en
SubscriptionService vormen hiervoor de technische basis.


---

## Implementatieverslag stap 66 — API-keyservice en beheerendpoints

**Datum:** 17 december 2026

**Status:** technisch geaccepteerd binnen de geteste LOCAL-scope; integrale regressietest geslaagd.

### Gerealiseerde componenten

| Bestand | Verantwoordelijkheid |
|---|---|
| lib/ApiKeyService.php | Aanmaken, lezen, wijzigen en statusbeheer |
| lib/ApiKeyRequest.php | Authenticatie, CSRF en requestvalidatie |
| lib/ApiKeyStatusRequest.php | Transactionele afhandeling van statusmutaties |
| scripts/dev-router.php | Expliciete LOCAL-routes |
| scripts/test-api-key-service.php | Functionele tests |
| scripts/test-api-key-atomicity.php | Rollback en foutinjectie |
| scripts/test-api-key-concurrency.php | Gelijktijdige transacties |
| scripts/test-api-key-http.php | HTTP-functionaliteit en beveiliging |

### HTTP-endpoints

Alle routes bevinden zich onder `/api/keys/` en zijn uitsluitend beschikbaar in LOCAL via de PHP-ontwikkelserver.

| Endpoint | Methode | Parameters | Successtatus |
|---|---|---|---:|
| list.php | GET | account_id | 200 |
| detail.php | GET | account_id, uuid | 200 |
| create.php | POST | account_id, name, optioneel description en expires_at | 201 |
| update.php | POST | account_id, uuid, name, description, expires_at | 200 |
| deactivate.php | POST | account_id, uuid | 200 |
| reactivate.php | POST | account_id, uuid | 200 |
| revoke.php | POST | account_id, uuid | 200 |

POST gebruikt JSON en X-CSRF-Token. account_id moet in JSON een positief geheel getal zijn; GET accepteert een canonieke positieve decimale waarde. Onbekende velden worden geweigerd. Update vervangt de volledige metadata; description en expires_at mogen null zijn. Datums gebruiken UTC in het formaat YYYY-MM-DD HH:MM:SS. Een gewijzigde vervaldatum moet in de toekomst liggen of null zijn.

Responses gebruiken de bestaande ApiResponse-structuur met ok/data of ok/error, no-store en nosniff. List retourneert data.keys; overige succesvolle key-endpoints retourneren data.key. Alleen create retourneert de oorspronkelijke key in data.key.key. De hash wordt niet geretourneerd.

Geteste foutstatussen omvatten 400 (ongeldige invoer), 401 (geen geldige sessie), 403 (CSRF of onvoldoende rechten), 404 (key niet gevonden binnen het account), 405 (onjuiste methode), 409 (quota of verboden statusovergang), 413 (request te groot) en 415 (content-type). Buiten LOCAL geldt de beschikbaarheidsbeperking; productieafhandeling is nog niet geaccepteerd.

### Autorisatie en levenscyclus

- Accountleden met owner-, editor- of viewer-rol mogen veilige metadata raadplegen; uitsluitend owners mogen muteren.
- Accountisolatie en sessieversie worden gecontroleerd. De sessieversie komt uit AuthSession, niet uit clientinvoer.
- Aanmaken, wijzigen van de vervaldatum en daadwerkelijke heractivering vereisen geldige API-abonnementsrechten.
- Bij verlopen abonnement blijven lezen, wijzigen van naam/omschrijving, deactiveren en intrekken mogelijk voor bevoegde gebruikers.
- Actieve en inactieve keys tellen mee voor het dynamische quota, ook wanneer de key verlopen is. Revoked keys tellen niet mee.
- Revoked is definitief; metadata en hash blijven behouden. Herhaalde identieke statusacties zijn no-ops. Een reeds actieve key heractiveren verandert geen rechten of versie.
- Nieuwe keys hebben nog geen origins of datasetrechten. Commerciële levering is daarmee nog niet gerealiseerd.

### Transactionele veiligheid

Mutaties vereisen een actieve PDO-transactie. De HTTP-laag commit vóór de succesresponse en voert rollback uit bij fouten. Accountvergrendeling serialiseert mutaties en quotacontroles voor hetzelfde account. De bestaande lockstrategie en READ-COMMITTED-isolatie blijven van toepassing.

Keymutatie, relevante auditregistratie en synchronisatiequeue worden atomair opgeslagen. Aanmaken start met sync_version 1 en synced_version 0. Wijzigingen in vervaldatum of status verhogen sync_version en voegen een pending queue-item toe. Naam- en omschrijvingswijzigingen worden geaudit zonder nieuwe synchronisatieversie. No-ops voegen geen audit- of queue-items toe.

Er worden geen Cloudflare-aanroepen uitgevoerd. Een pending queue-item is geen bewijs van synchronisatie of effectieve Worker-blokkering.

### Testresultaten en regressie

| Testscript | Geslaagd | Mislukt |
|---|---:|---:|
| test-api-key-service.php | 228 | 0 |
| test-api-key-atomicity.php | 73 | 0 |
| test-api-key-concurrency.php | 85 | 0 |
| test-api-key-http.php | 161 | 0 |
| Totaal stap 66 | 547 | 0 |
| Cumulatief fase 4 (stappen 64–66) | 755 | 0 |

De functionele tests omvatten ook organisatierollen. De HTTP-tests richten zich op persoonlijke accounts, authenticatie, CSRF, invoervalidatie, keylevenscyclus, accountscheiding, abonnementen, quota, audit, queue en sessie-invalidatie.

Atomiciteit is getest met dubbele queue-items en gesimuleerde auditfouten. De concurrencytests gebruiken afzonderlijke PHP-processen en PDO-verbindingen voor onder meer de laatste quotaslot, onafhankelijke accounts, concurrerende status- en expiratiewijzigingen en rollback.

De definitieve HTTP-run verwijderde 58 fixturegerelateerde records. De functionele en atomiciteitstests rapporteerden nul resterende testrecords. De laatste concurrency-run verwijderde 39 fixturegerelateerde records. Anonieme rate-limitregistraties worden bewust niet breed verwijderd; AUTO_INCREMENT-tellers kunnen toenemen.

### Acceptatie en beperkingen

Stap 66 is technisch geaccepteerd voor LOCAL. Er zijn geen openstaande fouten in de uitgevoerde tests. Dit is geen volledige penetratietest of garantie tegen alle mogelijke deadlocks. Volledige metadata-updates kunnen bij verouderde clientinvoer eerdere wijzigingen overschrijven.

Geen nieuwe migraties, Cloudflare-deployments of TEST-/PROD-wijzigingen waren nodig. Organisatierollen zijn op serviceniveau getest, niet opnieuw integraal via HTTP. Productieacceptatie en effectieve Worker-autorisatie blijven open.

### Vervolg

Stap 67 — Origin- en datasetrechten: validatie, account- en planrechten, originquota en transactionele synchronisatiequeue. Daarna volgen Cloudflare KV-integratie (68), queueverwerking en reconciliatie (69), Worker-integratie (70) en de resterende acceptatiestappen.

---

## Implementatieverslag stap 67 — Origin- en datasetrechten

**Datum:** 18 december 2026

**Status:** technisch geaccepteerd binnen de geteste LOCAL-scope; integrale service- en HTTP-regressietests geslaagd.

### Gerealiseerde componenten

| Bestand | Verantwoordelijkheid |
|---|---|
| lib/OriginValidator.php | Validatie, normalisatie en ontwikkelaarspresets |
| lib/ApiKeyAccessService.php | Lezen, toevoegen en verwijderen van origins en datasetrechten |
| lib/ApiKeyAccessRequest.php | Gemeenschappelijke HTTP-afhandeling van toegangsrechten |
| api/keys/origins/ | Drie origin-endpoints |
| api/keys/datasets/ | Drie dataset-endpoints |
| scripts/dev-router.php | Zes aanvullende expliciete LOCAL-routes |

### Originvalidatie en presets

Origins worden canoniek opgeslagen als scheme, hostname en optionele poort. Scheme en hostname worden naar lowercase genormaliseerd; standaardpoorten en een afsluitende slash worden verwijderd. HTTPS is vereist, behalve voor localhost, 127.0.0.1 en [::1], waar HTTP ook is toegestaan. Poorten moeten tussen 1 en 65535 liggen. Internationale domeinnamen moeten in ASCII/Punycode worden aangeboden.

Wildcards, paden, querystrings, fragmenten, gebruikersinformatie, niet-loopback-IP-adressen en ongeldige tekens worden geweigerd. Er vindt geen DNS-controle plaats. Een origin is een exacte combinatie van scheme, host en poort; CORS is geen zelfstandige authenticatiebeveiliging tegen niet-browserclients.

| Preset | Origin |
|---|---|
| cesium_sandcastle | https://sandcastle.cesium.com |
| localhost | http://localhost |
| localhost_vite | http://localhost:5173 |
| localhost_8080 | http://localhost:8080 |
| localhost_3000 | http://localhost:3000 |

Presets zijn optionele keuzes voor het toekomstige portaal. Ze worden niet automatisch toegekend en tellen na toevoeging mee voor het dynamische originquota. Het DATA-plan heeft momenteel tien origins per key. Een andere geldige lokale poort kan handmatig worden toegevoegd.

### Datasetrechten

De catalogus wordt dynamisch uit de database gelezen; datasetcodes zijn niet hardcoded. Een nieuwe toekenning vereist een actief datasetrecord, een gepubliceerde actuele versie en een toekenning aan het geldige abonnementsplan. Datasetcodes worden getrimd en naar lowercase genormaliseerd. Rechten worden aan de dataset toegekend, niet aan een specifieke versie.

Bestaande toekenningen blijven zichtbaar en verwijderbaar wanneer een dataset niet langer beschikbaar of toegestaan is. Nieuwe catalogusitems worden niet automatisch aan bestaande keys toegekend. De vier bestaande datasets zijn tijdens deze implementatie niet gewijzigd.

Toegekende rechten zijn niet hetzelfde als effectieve rechten. De toekomstige synchronisatie moet de toekenningen combineren met actuele key-, account-, abonnements- en datasetstatus. Wijzigingen in publicatie of planrechten moeten eveneens leiden tot herberekening en synchronisatie van de getroffen keys.

### Autorisatie, quota en levenscyclus

- Owner, editor en viewer mogen de toekenningen van keys binnen hun eigen account raadplegen; alleen owners mogen muteren.
- Nieuwe toekenningen vereisen geldige API-abonnementsrechten en een niet-verlopen, niet-ingetrokken key. Inactieve keys mogen worden voorbereid.
- Bij FREE of een verlopen abonnement blijven lezen en verwijderen mogelijk voor bevoegde gebruikers. Ook verlopen keys kunnen rechten verliezen.
- Een dubbele toevoeging of verwijdering van een ontbrekende toekenning is een no-op. Een dubbele toevoeging verruimt geen rechten en is ook toegestaan bij bereikt quota of verlopen rechten, zolang de key niet revoked is.
- Revoked keys blijven leesbaar, maar elke mutatie wordt geweigerd, inclusief no-ops.
- Het verwijderen van de laatste origin of dataset verandert de keystatus niet.
- Het originquota wordt uit het abonnementsplan gelezen en onder accountvergrendeling gecontroleerd. Er is geen afzonderlijk numeriek datasetquota.

### HTTP-endpoints

Alle onderstaande routes vallen onder `/api/keys/` en zijn uitsluitend beschikbaar in LOCAL via de PHP-ontwikkelserver.

| Endpoint | Methode | Parameters | Autorisatie |
|---|---|---|---|
| origins/list.php | GET | account_id, uuid | Member |
| origins/add.php | POST | account_id, uuid, origin | Owner |
| origins/remove.php | POST | account_id, uuid, origin | Owner |
| datasets/list.php | GET | account_id, uuid | Member |
| datasets/add.php | POST | account_id, uuid, dataset_code | Owner |
| datasets/remove.php | POST | account_id, uuid, dataset_code | Owner |

De bestaande ApiKeyRequest verzorgt authenticatie, sessiecontrole, toegestane velden en CSRF bij POST. POST gebruikt JSON met een positief geheel getal voor account_id. GET accepteert een canonieke positieve decimale waarde. De sessieversie komt uit de server-side sessie. Alle succesvolle acties retourneren HTTP 200 met de actuele lijst van toegekende origins of datasets; de originlijst bevat ook de ontwikkelaarspresets. Er worden geen oorspronkelijke API-keys of hashes geretourneerd.

| HTTP | Foutcode of categorie |
|---:|---|
| 400 | INVALID_REQUEST; ongeldige JSON of invoer |
| 401 | UNAUTHENTICATED |
| 403 | INVALID_CSRF_TOKEN, ACCESS_DENIED, API_ACCESS_DENIED, DATASET_ACCESS_DENIED |
| 404 | API_KEY_NOT_FOUND |
| 405 | METHOD_NOT_ALLOWED |
| 409 | API_KEY_REVOKED, API_KEY_EXPIRED, ORIGIN_QUOTA_EXCEEDED |
| 413 | PAYLOAD_TOO_LARGE |
| 415 | Ongeldig content-type |
| 500 | INTERNAL_ERROR |
| 503 | API_KEYS_UNAVAILABLE buiten de toegestane omgeving |

### Transactionele veiligheid en concurrency

Mutaties vereisen een actieve PDO-transactie. De HTTP-laag commit vóór de succesresponse en voert rollback uit bij fouten. Elke daadwerkelijke wijziging van een origin of dataset verhoogt sync_version exact eenmaal, schrijft een pending queue-item en registreert een audit-event in dezelfde transactie. Origins en datasets delen dezelfde synchronisatieversiereeks. No-ops wijzigen de versie, queue en audit niet.

Audit-events: api_key.origin_added, api_key.origin_removed, api_key.dataset_added en api_key.dataset_removed. Metadata bevat account_id, sync_version en de betrokken origin of datasetcode.

Atomiciteit is gecontroleerd voor alle vier mutaties met een dubbele queueversie (databaseconstraint) en gesimuleerde auditfouten. Rollback herstelde de key, queue, audit en beide soorten toekenningen. Normale mutaties na foutinjectie slaagden.

De concurrencytests gebruiken afzonderlijke PHP-processen en PDO-verbindingen onder READ COMMITTED. Elf scenario's omvatten de laatste originslot, dubbele toevoegingen en verwijderingen, gecombineerde origin- en datasetmutaties, toevoegen gevolgd door verwijderen, rollback met wachtende mutatie, onafhankelijke accounts en intrekking gevolgd door datasettoekenning. De geteste eindtoestanden en pending versiereeksen waren correct. Dit is geen bewijs dat alle mogelijke deadlocks uitgesloten zijn.

### Testresultaten en regressie

| Testscript | Geslaagd | Mislukt |
|---|---:|---:|
| test-origin-validator.php | 255 | 0 |
| test-api-key-access-service.php | 114 | 0 |
| test-api-key-dataset-service.php | 86 | 0 |
| test-api-key-access-atomicity.php | 110 | 0 |
| test-api-key-access-concurrency.php | 86 | 0 |
| test-api-key-access-http.php | 202 | 0 |
| Totaal stap 67 | 853 | 0 |

De integrale serviceregressie omvatte 433 bestaande en 651 nieuwe controles (1084/1084). De bestaande HTTP-regressie slaagde met 161/161. De nieuwe HTTP-tests controleerden alle zes routes, authenticatie, methoden, CSRF, invoer, accountisolatie, presets, quota, datasetrechten, statusovergangen, queue, audit en sessie-invalidatie. Organisatierollen zijn op serviceniveau getest en niet opnieuw integraal via HTTP.

De functionele en atomiciteitstests rapporteerden nul resterende tijdelijke records. De concurrencytests bevestigden cleanup van beide accounts en beide tijdelijke datasets. De nieuwe HTTP-test verwijderde 95 accountgerelateerde fixturerecords en bevestigde datasetcleanup. De bestaande HTTP-regressie verwijderde 58 fixturerecords. Anonieme rate-limitregistraties worden niet breed verwijderd; AUTO_INCREMENT-tellers kunnen toenemen. Geforceerde procesonderbreking kan tijdelijke fixtures achterlaten.

### Cumulatieve testresultaten fase 4

| Stap | Geslaagd | Mislukt |
|---|---:|---:|
| 64 — API-keygenerator | 47 | 0 |
| 65 — Autorisatie en abonnementen | 161 | 0 |
| 66 — API-keymanagement | 547 | 0 |
| 67 — Origin- en datasetrechten | 853 | 0 |
| Totaal | 1608 | 0 |

Herhaalde regressietests zijn niet dubbel meegeteld.

### Acceptatie en beperkingen

Stap 67 is technisch geaccepteerd binnen de geteste LOCAL-scope. Er zijn geen openstaande fouten in de uitgevoerde tests. Geen nieuwe databasemigraties, wijzigingen aan bestaande authenticatie- of API-keyservices, externe Cloudflare-aanroepen of TEST-/PROD-deployments waren nodig.

De tests vormen geen volledige penetratietest. Pending queue-items bewijzen uitsluitend dat synchronisatie is aangevraagd; zij bewijzen geen KV-write, wereldwijde propagatie of effectieve Worker-autorisatie. De foutafhandeling buiten LOCAL en productieacceptatie blijven open.

### Vervolg

Stap 68 — Cloudflare KV-integratie: beveiligde toegang tot de TEST-namespace, veilige configuratie, effectieve rechten en gecontroleerde KV-operaties. Daarna volgen queueverwerking, retries en reconciliatie (69), Worker v0.3.0 (70), integratie- en beveiligingstests (71) en documentatie en acceptatie (72). PROD blijft ongemoeid.


## Stap 68 — Cloudflare KV-integratie (18 december 2026)

### Scope en infrastructuur

De PHP-backend kan zelfstandig records lezen, schrijven en verwijderen in de bestaande Cloudflare TEST-namespace `3dtilesnederland-api-keys-test` (binding `API_KEYS`). De namespace-ID is `fe8156715abd4e98adab85ab9eca8b20`. De bestaande Worker `3dtilesnederland-api-test`, het domein `api-test.3dtiles.nl` en de private R2-bucket blijven ongewijzigd. MariaDB blijft de gezaghebbende gegevensbron. Er is geen databasequery per tile-request en er zijn geen nieuwe migraties of Composer-packages nodig.

### Account API-token

In het Cloudflare-dashboard is via Account API tokens een afzonderlijk token `3dtilesnederland-kv-test` aangemaakt met uitsluitend Workers KV Storage Read en Write. Er zijn geen aanvullende R2-, DNS- of Worker-deploymentrechten toegekend. Het token heeft geen vervaldatum en geen IP-filter. Deze keuze voorkomt uitval door onverwacht verlopen credentials, maar vereist veilige opslag, handmatige rotatie en intrekking bij vermoeden van uitlekken.

De beschikbare resourcekeuze voor KV was Entire Account; individuele KV-namespaces konden in het getoonde configuratiescherm niet worden geselecteerd. Het token zelf is dus niet technisch beperkt tot TEST. De expliciete namespacecontrole in PHP voorkomt onbedoelde toegang vanuit deze service, maar beperkt misbruik van een gelekt token niet. Voor productie moet deze afweging opnieuw worden beoordeeld.

### Configuratie en omgevingsscheiding

De bestaande `config/bootstrap.php` blijft ongewijzigd. De loader selecteert en valideert de applicatieomgeving en database-identiteit en publiceert de configuratievariabelen. De lokale `.env` bevat:

```ini
CLOUDFLARE_ACCOUNT_ID=
CLOUDFLARE_KV_NAMESPACE_ID=
CLOUDFLARE_API_TOKEN=
```

Bovenstaande waarden zijn bewust weggelaten; `.env.example` bevat uitsluitend lege placeholders. De echte waarden worden lokaal ingevuld. `.env`, `.env.test` en `.env.prod` worden door Git genegeerd. Voor `.env` is chmod 600 uitgevoerd; dezelfde rechten zijn aanbevolen voor de overige geheime bestanden. De TEST- en PROD-deploymentconfiguratie is niet uitgebreid met Cloudflare-credentials. Gebruik geen VITE_-prefix en publiceer geen tokens, configuratiedumps of requestheaders.

De constructor van `lib/CloudflareKvService.php` accepteert voorlopig uitsluitend APP_ENV=local en exact het vastgelegde account-ID en TEST-namespace-ID. Een ontbrekend of ongeldig token en ontbrekende cURL-extensie leiden tot een exception. De constructor doet geen netwerkrequest. De lokale configuratie en een afzonderlijke read-only REST-aanroep naar de namespace-metadata zijn succesvol gecontroleerd: HTTP 200, cURL-code 0, success true en de verwachte naam en ID.

### CloudflareKvService

De service gebruikt PHP cURL en de officiële REST API, met vaste HTTPS-basis-URL `https://api.cloudflare.com/client/v4`. De value-operaties gebruiken `/accounts/{account_id}/storage/kv/namespaces/{namespace_id}/values/{key}`. De sleutel is exact 64 lowercase hexadecimale tekens (SHA-256); de oorspronkelijke API-key wordt niet opgeslagen in KV.

| Publieke methode | Gedrag |
|---|---|
| `__construct()` | Configuratie valideren en URL initialiseren |
| `get(string $key): ?array` | JSON-object ophalen; HTTP 404 retourneert null |
| `put(string $key, array $value): void` | Associatieve array als JSON-object schrijven |
| `delete(string $key): void` | Record verwijderen |

PUT weigert lijsten (ook een lege array) en niet-serialiseerbare waarden. GET vereist een JSON-object en decodeert dit naar een associatieve array. De JSON-dieptelimiet is 64. PUT en DELETE vereisen zowel een succesvolle HTTP-status als een JSON-response met success strikt true. De service valideert transport en JSON-vorm, niet de inhoudelijke toegangsrechten.

### Transport en foutafhandeling

- Connectietimeout 10 seconden; totale requesttimeout 30 seconden.
- HTTPS-only, TLS-peer- en hostnamevalidatie verplicht; redirects en verbose logging uitgeschakeld.
- Bearer-authenticatie via requestheader; JSON-content-type bij PUT.
- cURL-handle wordt in finally gesloten.
- Transportfouten bevatten een numerieke cURL-code; niet-succesvolle HTTP-statussen worden als exceptioncode meegegeven.
- Ongeldige JSON of ontbrekende success-indicator veroorzaakt een exception. Responsebody en token worden niet opgenomen in de eigen foutmeldingen.
- Geen automatische retries in deze service. Retrybeleid, backoff, foutregistratie en herstel horen bij stap 69.

GET behandelt momenteel iedere HTTP 404 als afwezig record. De integratietest bevestigt dit voor een werkelijk ontbrekende key in de juiste namespace, maar onderscheidt niet alle mogelijke oorzaken van een 404. Bij verdere synchronisatieontwikkeling moet deze beperking worden meegenomen. De lokale tests controleren responsevalidators rechtstreeks en simuleren niet de volledige HTTP-transportlaag.

### Voorgesteld KV-recordcontract voor stap 69

```json
{
    "account_id": 123,
    "api_key_id": "550e8400-e29b-41d4-a716-446655440000",
    "sync_version": 1,
    "active": true,
    "allowed_origins": ["https://sandcastle.cesium.com", "http://localhost:5173"],
    "allowed_datasets": ["buildings_nl", "trees_nl"],
    "expires_at": "2027-01-18T00:00:00Z"
}
```

Dit is het afgesproken ontwerp, nog geen automatisch uit MariaDB opgebouwde payload. api_key_id is de publieke UUID; sync_version komt uit MariaDB. Geen oorspronkelijke key, klantnaam of e-mailadres in de payload. De effectieve vervaldatum is bij geldige toegang de vroegste van de eventuele keyvervaldatum en het einde van de abonnementsperiode, in UTC ISO 8601. Effectieve rechten moeten actuele account-, key-, abonnements- en datasetstatus combineren. De vier bestaande autorisatievelden blijven behouden voor compatibiliteit met de geïnventariseerde Worker v0.2.0. De actieve deployment moet nog worden vergeleken met de repositorybroncode.

### Testresultaten

| Testscript | Geslaagd | Mislukt |
|---|---:|---:|
| test-cloudflare-kv-service.php | 82 | 0 |
| test-cloudflare-kv-integration.php | 10 | 0 |
| Totaal stap 68 | 92 | 0 |

De lokale tests gebruiken fictieve credentials en voeren geen beoogde netwerkrequests uit. Dekking: configuratie 21, keyvalidatie 28, JSON-input 7, HTTP-statusvalidatie 15 en mutation responses 11. Private validators worden via Reflection getest. PHP-syntax en initialisatie zijn succesvol gecontroleerd.

De echte TEST-integratietest bevestigde generatie van een tijdelijke hash, initiële afwezigheid, PUT, exacte GET-inhoud, wijziging van sync_version, opnieuw GET, deactivering, controle van deactivering, DELETE en bevestigde afwezigheid. Het testrecord had geen toegestane origins of datasets. Het script gebruikt begrensde hercontroles, wachttijd tussen mutaties en cleanup in finally. Alle tien controles slaagden. De bestaande klantregistraties waren geen doel van deze test.

KV is eventually consistent. Een succesvolle REST-write of REST-read bewijst geen onmiddellijke wereldwijde Worker-propagatie. Geforceerde procesonderbreking of een netwerkstoring tijdens cleanup kan tijdelijke records achterlaten. Een succesvolle write gevolgd door een timeout kan een onzekere uitkomst hebben; stap 69 moet hiermee rekening houden.

### Regressie en cumulatieve resultaten

De bestaande databaseverbinding is opnieuw succesvol getest: LOCAL, MariaDB 12.3.4, utf8mb4, utf8mb4_unicode_ci, TLS actief (TLS_AES_256_GCM_SHA384), 27 databaseobjecten (tabellen en views). De diff van `.env.example` bevat uitsluitend lege Cloudflare-placeholders. De volledige eerdere functionele suites zijn niet opnieuw uitgevoerd, omdat de bestaande PHP-services niet zijn gewijzigd.

| Stap | Geslaagd | Mislukt |
|---|---:|---:|
| 64 — API-keygenerator | 47 | 0 |
| 65 — Autorisatie en abonnementen | 161 | 0 |
| 66 — API-keymanagement | 547 | 0 |
| 67 — Origin- en datasetrechten | 853 | 0 |
| 68 — Cloudflare KV-integratie | 92 | 0 |
| Totaal fase 4 | 1700 | 0 |

Handmatige configuratie-, metadata- en databasecontroles zijn niet als extra geautomatiseerde assertions meegeteld. De cumulatieve stand is geen nieuwe integrale regressierun.

### Acceptatie en vervolg

De technische KV-integratie is geaccepteerd binnen de geteste LOCAL/Cloudflare TEST-scope. Er zijn geen openstaande fouten in de uitgevoerde tests. Definitieve Git-controle en commit volgen na deze documentatie-update. Geen PROD-aanroepen of Worker-deployment waren onderdeel van stap 68.

Stap 69 realiseert ApiKeySyncService, effectieve rechten, verwerking van de transactionele queue, retries/backoff, herstel van vastgelopen verwerking, foutsignalering en reconciliatie. Voorkom dat oudere writes nieuwere rechten overschrijven; sync_version alleen is daarvoor geen garantie. Wijzigingen in account-, abonnements- en datasetstatus moeten ook worden verwerkt. Bij een verlopen of ingetrokken Cloudflare-token kunnen bestaande Worker-records blijven functioneren terwijl intrekkingen niet meer worden gesynchroniseerd; dit vereist monitoring en herstel. Stap 70 behandelt Worker v0.3.0, stap 71 integratie- en beveiligingstests en stap 72 definitieve documentatie en acceptatie. Wereldwijde propagatie, effectieve Worker-autorisatie en productieacceptatie blijven open.

## Stap 69 — Synchronisatie, retries en reconciliatie (20 december 2026)

### Scope en gerealiseerde componenten

MariaDB blijft de bron van waarheid voor API-toegang. De PHP-backend verwerkt de bestaande transactionele `api_key_sync_queue` en schrijft effectieve configuraties naar Cloudflare Workers KV TEST. De implementatie is technisch afgerond voor LOCAL; de Worker zelf is niet gewijzigd of gedeployed.

| Bestand | Verantwoordelijkheid |
|---|---|
| `lib/ApiKeySyncService.php` | Effectieve configuratie, locking, queue, retries, recovery en reconciliatie |
| `lib/CloudflareKvService.php` | REST-transport, getypeerde fouten en nauwkeurige herkenning van ontbrekende keys |
| `scripts/sync-api-keys.php` | CLI-verwerking van synchronisatieopdrachten |
| `scripts/reconcile-api-keys.php` | CLI-inspectie en inplannen van herstel |

Geen nieuwe databasemigraties of dependencies. De bestaande database- en abonnementsservices worden hergebruikt.

```mermaid
flowchart LR
    M[MariaDB] --> Q[Transactionele queue]
    Q --> S[Synchronisatieworker]
    S --> K[Workers KV TEST]
    M --> I[Reconciliation worker]
    K --> I
    I --> Q
```

### Effectieve configuratie

`buildEffectiveConfiguration()` leest een consistente database-snapshot in een zelfstandige read-only REPEATABLE READ-transactie. Het KV-contract uit stap 68 is gerealiseerd: account_id (integer), api_key_id (publieke UUID), sync_version (integer), active (boolean), allowed_origins en allowed_datasets (lijsten van strings), expires_at (UTC ISO 8601). De KV-key is de SHA-256-hash; de originele key wordt niet verzonden.

Actieve toegang vereist een actieve, niet-verlopen key en geldige account- en abonnementsrechten via SubscriptionService. Voor persoonlijke accounts moet de eigenaar actief en geverifieerd zijn. Organisatieaccounts zijn onafhankelijk van de status van individuele leden. Datasetrechten zijn de doorsnede van toegewezen en actuele beschikbare datasets. Origins worden canoniek gevalideerd; lijsten worden gesorteerd. De effectieve vervaldatum is de vroegste van keyvervaldatum (indien aanwezig) en abonnementseinde. Bij geweigerde toegang wordt active false geschreven met lege rechten en vaste expires_at `2000-01-01T00:00:00Z`. Deze deterministische waarde voorkomt voortdurende afwijkingen bij reconciliatie. Inactieve en ingetrokken keys worden als geweigerde configuratie geschreven, niet routinematig verwijderd.

### Exclusieve lock en queueverwerking

Beide CLI-workers gebruiken dezelfde MariaDB advisory lock `3dtilesnederland:local:api-key-sync`, met GET_LOCK en wachttijd 0. De lock behoort toe aan de niet-persistente PDO-verbinding, blijft behouden bij commit/rollback en wordt bij disconnect vrijgegeven. Recursieve acquisitie en vrijgave door een andere verbinding worden geweigerd. De centrale omgevingscontrole vereist CLI, APP_ENV local en de exacte LOCAL-database. CloudflareKvService controleert afzonderlijk de TEST-configuratie.

| Queue-status | Betekenis |
|---|---|
| pending | Beschikbaar vanaf next_attempt_at |
| processing | Geclaimd door een worker; attempts verhoogd |
| completed | KV-write bevestigd en databaseadministratie bijgewerkt |
| failed | Permanente fout of pogingen uitgeput |
| superseded | Opdracht vervangen of actuele versie al gesynchroniseerd |

`claimNextJob()` claimt één beschikbare opdracht in volgorde next_attempt_at, id. Claim en eigenaarschap worden transactioneel vastgelegd. `inspectClaimedJob()` controleert versies en eigenaarschap. Een oudere opdracht wordt alleen overgeslagen bij een passende vervangende pending opdracht of wanneer de actuele versie al gesynchroniseerd is. Inconsistente toestanden leiden tot een veilige abort.

`executeClaimedJob()` bouwt de actuele effectieve configuratie en schrijft deze via `synchronizeKey()`. Er blijft geen databasetransactie open tijdens het netwerkrequest. Na bevestigde write werkt `markJobCompleted()` de keyversie, last_synced_at en queueadministratie atomair bij. De werkelijk geschreven versie wordt geregistreerd; versieregressie en versies voorbij de actuele databaseversie worden geweigerd. Bij een SQL-fout na een geslaagde write blijft herstel mogelijk via de processing-status. De geserialiseerde workers voorkomen normale overlappende writes; een onzekere uitkomst van een netwerkrequest of externe writer kan niet uitsluitend met sync_version worden uitgesloten.

### Foutafhandeling, retries en crash recovery

Cloudflare HTTP- en transportfouten hebben afzonderlijke exceptiontypen met numerieke codes. GET retourneert uitsluitend null bij HTTP 404 met success false en precies één fout met numerieke code 10009 (key not found). Een ontbrekende namespace (10013), onbekende fout of ongeldige response wordt niet als ontbrekende key behandeld. Dit vervangt het algemene 404-gedrag uit stap 68.

| Fout | Afhandeling |
|---|---|
| HTTP 408, 429, 5xx | Retry |
| Tijdelijke DNS-, connectie-, timeout-, send/receive- en lege-responsefouten | Retry |
| Overige HTTP-/transportfouten | Failed |
| InvalidArgumentException / DomainException | Failed |
| Databasefout of onverwachte exception | Veilige abort |

| Mislukte poging | Volgende poging na |
|---:|---|
| 1 | 60 seconden |
| 2 | 300 seconden |
| 3 | 900 seconden |
| 4 | 3600 seconden |
| 5 | Geen; failed |

Attempts worden bij claim verhoogd, niet bij foutregistratie. Foutregistratie gebruikt veilige vaste meldingen en numerieke codes, geen responsebody, token of originele key. Bij een onverwachte abort blijft de geclaimde opdracht beschikbaar voor recovery. `recoverInterruptedJobs()` wordt uitsluitend na acquisitie van de exclusieve lock bij startup van de synchronisatieworker uitgevoerd. Processing-opdrachten met minder dan vijf pogingen worden onmiddellijk pending; vanaf vijf pogingen worden zij failed. De pogingenteller blijft behouden. Een echte SIGKILL-test bevestigt dat de lock vrijkomt en de gecommitteerde opdracht kan worden hersteld.

### Reconciliatie

`inspectSynchronization()` vergelijkt de actuele databaseconfiguratie met het KV-record zonder wijzigingen. `compareConfigurations()` retourneert synchronized, missing of different, met uitsluitend afwijkende veldnamen. Volgorde van velden en lijstelementen is niet relevant; onbekende extra velden worden genegeerd. Ontbrekende velden, verkeerde types, dubbele of afwijkende lijstwaarden worden gedetecteerd. Lijsten moeten uitsluitend strings bevatten voordat zij worden gesorteerd.

`scheduleReconciliation()` controleert de geobserveerde versie opnieuw binnen een zelfstandige transactie. Bij een afwijking wordt de versie verhoogd en een pending herstelopdracht atomair toegevoegd; bestaande historie blijft behouden. De methode schrijft niet naar KV. Reeds pending/processing opdrachten worden niet gedupliceerd; failed opdrachten blokkeren automatisch opnieuw inplannen. Verouderde inspecties worden overgeslagen. Een recente synchronisatie (minder dan vijf minuten geleden) stelt herstel uit om onnodige writes door propagatieverschillen te beperken. Deze periode is een heuristiek, geen propagatiegarantie.

Reconciliatie detecteert ook gewijzigde effectieve rechten zonder eerdere versieophoging, zoals schorsing van een persoonlijke eigenaar. Direct transactioneel enqueue bij alle toekomstige account-, plan-, abonnements- en datasetmutaties blijft een aandachtspunt; periodieke inspectie is een vangnet en geen onmiddellijke intrekkingsgarantie.

### CLI-workers en operationeel beheer

| Eigenschap | Synchronisatie | Reconciliatie |
|---|---|---|
| Script | sync-api-keys.php | reconcile-api-keys.php |
| Beoogd croninterval | Iedere minuut | Iedere 15 minuten |
| Batchlimiet | 100 opdrachten | 100 keys |
| Zachte tijdslimiet | 50 seconden | 50 seconden |
| Lock bezet | Overslaan | Overslaan |
| Exitcode 0 | Normale run of lock bezet | Normale run of lock bezet |
| Exitcode 1 | Onverwachte fout / ongeldige omgeving | Onverwachte fout / ongeldige omgeving |

De tijdslimiet is zacht: een lopende opdracht of inspectie wordt afgehandeld. De synchronisatieworker herstelt eerst onderbroken opdrachten. Een individuele mislukte synchronisatie wordt geregistreerd en hoeft geen procesfout te zijn. Monitor daarom ook unsuccessful, failed, achterstand en leeftijd van pending opdrachten, niet alleen exitcodes.

Reconciliatie gebruikt keyset-paginering op api_keys.id. Het cursorbestand `$HOME/private/3dtilesnederland/reconciliation/local/cursor` bewaart het laatst afgehandelde ID. Directoryrechten 700 en bestandsrechten 600 zijn lokaal bevestigd. Updates zijn atomair; ontbrekend bestand begint bij 0, ongeldige inhoud leidt tot een fout, een volledige scan zet de cursor terug naar 0. Een batchgrens of onderbreking bewaart voortgang. De cursor bevat geen secrets. Een permanent falende inspectie kan verdere voortgang blokkeren; monitor dit en herstel de oorzaak.

Handmatige LOCAL-uitvoering vanuit de repository:

```bash
MIGRATION_ENV=local php scripts/sync-api-keys.php
MIGRATION_ENV=local php scripts/reconcile-api-keys.php
```

De scripts vereisen expliciete LOCAL-selectie. Bovenstaande opdrachten zijn geen productiecronconfiguratie. Reguliere logging bevat UTC-tijd, afsluitreden, tellers en duur; geen raw keys, hashes of tokens. Testdiagnostiek kan tijdelijke fixturehashes bevatten.

### Testresultaten en regressie

Op 20 december 2026 zijn de volgende 21 testscripts sequentieel uitgevoerd op de lokale ontwikkelomgeving. Alle gerapporteerde assertions zijn geslaagd.

| Testscript | Geslaagd | Mislukt |
|---|---:|---:|
| test-api-key-sync-claim.php | 37 | 0 |
| test-api-key-sync-comparison.php | 56 | 0 |
| test-api-key-sync-completed.php | 44 | 0 |
| test-api-key-sync-configuration.php | 104 | 0 |
| test-api-key-sync-crash.php | 18 | 0 |
| test-api-key-sync-execution.php | 24 | 0 |
| test-api-key-sync-failed.php | 61 | 0 |
| test-api-key-sync-failure-classification.php | 38 | 0 |
| test-api-key-sync-inspection-errors.php | 14 | 0 |
| test-api-key-sync-inspection.php | 35 | 0 |
| test-api-key-sync-integration.php | 33 | 0 |
| test-api-key-sync-lock.php | 20 | 0 |
| test-api-key-sync-queue-integration.php | 46 | 0 |
| test-api-key-sync-reconciliation-integration.php | 95 | 0 |
| test-api-key-sync-reconciliation.php | 60 | 0 |
| test-api-key-sync-recovery.php | 31 | 0 |
| test-api-key-sync-superseded.php | 75 | 0 |
| test-api-key-sync-worker.php | 16 | 0 |
| test-api-key-reconciliation-cursor.php | 15 | 0 |
| test-api-key-reconciliation-worker.php | 23 | 0 |
| test-cloudflare-kv-not-found.php | 10 | 0 |
| Totaal stap 69 | 855 | 0 |

De tests combineren echte MariaDB LOCAL- en Cloudflare TEST-integratie met geïsoleerde simulaties van transportfouten, cursor/batchgedrag en SQL-fouten. De echte worker-integratietests bevestigen afzonderlijke PHP-processen, exacte KV-payloads, queue- en versieadministratie, lockvrijgave en cleanup. De regressie bevestigt ook de twee laatste securitycorrecties: centrale omgevingscontrole in synchronizeKey en stringvalidatie vóór sorteren. De 56 comparison-tests omvatten tien nieuwe controles op ongeldige lijstelementen zonder PHP-waarschuwingen. De laatste aangeleverde regressielog bevat alle functionele totalen, niet de afzonderlijke syntaxcontrole-uitvoer.

### Cumulatieve testresultaten fase 4

| Stap | Geslaagd | Mislukt |
|---|---:|---:|
| 64 — API-keygenerator | 47 | 0 |
| 65 — Autorisatie en abonnementen | 161 | 0 |
| 66 — API-keymanagement | 547 | 0 |
| 67 — Origin- en datasetrechten | 853 | 0 |
| 68 — Cloudflare KV-integratie | 92 | 0 |
| 69 — Synchronisatie, retries en reconciliatie | 855 | 0 |
| Totaal fase 4 | 2555 | 0 |

Herhaalde regressies en handmatige controles zijn niet dubbel meegeteld. De cumulatieve stand is geen nieuwe integrale regressie van alle voorgaande stappen.

### Acceptatie en deployment-aandachtspunten

Stap 69 is technisch geaccepteerd binnen de geteste LOCAL/Cloudflare TEST-scope. Definitieve Git-controle, commit en push volgen na deze documentatie-update. Geen productieaanroepen, productiecronjobs of Worker-deployment zijn onderdeel van deze acceptatie. De tests vormen geen volledige penetratietest.

Voor deployment blijven de volgende punten open:

- Afzonderlijke vertrouwde TEST-/PROD-configuratie, databasegebruikers, locks, KV-namespaces en credentials; huidige LOCAL-guards niet zonder expliciete omgevingsvalidatie verruimen. Het accountbrede KV-token uit stap 68 blijft een aandachtspunt.
- Hostinger PHP-CLI-pad, ondersteunde cronintervallen, private cursordirectory, permissies en logrotatie verifiëren. Voorkom ongewenste overlap en controleer voortgang van beide workers.
- Monitoring en operationeel herstel van failed/blocked opdrachten, achterstand, tokenproblemen en langdurige lock- of inspectiefouten vastleggen. Geen automatische onbeperkte retries.
- Directe enqueue voor relevante account-, abonnements-, plan- en datasetmutaties realiseren waar nog ontbrekend. Reconciliatie kan bij grote aantallen meerdere runs nodig hebben.
- Cloudflare KV is eventually consistent. REST-readback is geen bewijs van wereldwijde edge-propagatie. Intrekking kan vertraagd zijn, vooral bij storingen of een mislukte synchronisatie. Valideer daadwerkelijke Worker-autorisatie, expiry, revocation en propagatie afzonderlijk.
- Controleer de actieve Worker tegen de gereconstrueerde repositoryversie, URL-logging, DEMO-isolatie, current-paden, CORS en abuse controls vóór publieke beschikbaarstelling.
- Controleer bij onderbroken tests eventuele achtergebleven fixtures; verwijder nooit ongecontroleerd klantrecords of de volledige KV-namespace.

### Vervolg

Stap 70 — Worker v0.3.0, DEMO-route en intrekken van keys. Daarna stap 71 (integratie- en beveiligingstests) en stap 72 (documentatie en formele faseacceptatie). Productieacceptatie blijft afzonderlijk.

## Stap 70 — Cloudflare Worker v0.3.0

### Doelstelling

Uitbreiding van de bestaande Cloudflare Worker met publieke DEMO-toegang en beveiligde DATA-toegang, met behoud van achterwaartse compatibiliteit met de bestaande Ommoord-integraties.

De implementatie is voorbereid voor Cloudflare TEST. Productie blijft ongewijzigd.

### API-routes

| Route | Autorisatie |
|---|---|
| `/demo/ommoord/tileset.json` | Publiek, zonder API-key |
| `/v1/{APIKEY}/{dataset}/tileset.json` | API-key, origin, datasetrechten en vervaldatum |
| `/v1/{APIKEY}/ommoord/tileset.json` | Bestaande legacy-autorisatie |

De DEMO-route ondersteunt uitsluitend Ommoord en vereist geen KV-lookup. Voor DEMO geldt wildcard-CORS. Voor DATA geldt een exacte origin-controle op basis van de KV-configuratie.

### R2-opslagstructuur

De private bucket `3dtilesnederland-test` bevat de volgende prefixes:

| Prefix | Objecten | Omvang |
|---|---:|---:|
| ommoord/ | 40 | 21,8 MiB |
| demo/ommoord/ | 40 | 21,8 MiB |
| buildings_nl/current/ | 40 | 21,8 MiB |
| trees_nl/current/ | 40 | 21,8 MiB |
| streetlights_nl/current/ | 40 | 21,8 MiB |
| forests_nl/current/ | 40 | 21,8 MiB |
| Totaal | 240 | circa 131 MiB |

Alle vijf nieuwe prefixes bevatten tijdelijk een kopie van de oorspronkelijke Ommoord-dataset. De landelijke datasets worden pas tijdens de publicatiefase toegevoegd.

De kopieën zijn server-side uitgevoerd via AWS CLI met een afzonderlijk R2-profiel en een token met Object Read & Write-rechten voor uitsluitend de TEST-bucket.

De objectaantallen en gerapporteerde omvang zijn gecontroleerd. Individuele checksums zijn niet afzonderlijk vergeleken.

### Autorisatie en beveiliging

- API-keys bestaan uit 22 base64url-tekens.
- KV-lookup vindt plaats op basis van SHA-256.
- Active-status moet strikt boolean true zijn.
- Een geldige toekomstige expires_at is verplicht.
- Origin en dataset moeten expliciet toegestaan zijn.
- Datasetcodes en objectpaden worden gevalideerd.
- DEMO- en DATA-prefixes zijn gescheiden.
- De datasetcode demo is gereserveerd.
- De bestaande Ommoord-prefix blijft beschikbaar via de legacy-route.
- GET, HEAD en OPTIONS worden ondersteund.
- Niet-ondersteunde HTTP-methoden worden geweigerd.
- Interne KV- en R2-fouten resulteren in een generieke HTTP 500-response.
- Responses gebruiken Cache-Control: no-store.

### Handmatige TEST-configuratie

Voor de geïsoleerde Worker-tests zijn vijf KV-records beschikbaar:

| Record | Functie |
|---|---|
| 3DCityTour API Test | Bestaande integratie |
| Demo Customer | Oud testrecord |
| Customer API Test | Beperkte origin- en datasetrechten |
| DATA API Test | Toegang tot alle vier DATA-datasets |
| Expired API Test | Controle van verlopen API-keys |

De handmatige testrecords staan los van de databasegestuurde synchronisatie.

De vier bruikbare testcredentials worden uitsluitend lokaal opgeslagen in het niet-gecommitteerde .env-bestand:

- TILESETS_API_KEY
- CUSTOMER_API_KEY
- DATA_API_KEY
- EXPIRED_API_KEY

De oude Demo Customer-key is niet meer beschikbaar en kan na verificatie worden ingetrokken.

### Lokale regressietests

Op 20 december 2026 is de volledige lokale Worker-testset succesvol uitgevoerd.

| Testgroep | Geslaagd | Mislukt |
|---|---:|---:|
| Bestaande regressietests | 47 | 0 |
| DEMO | 12 | 0 |
| DATA | 16 | 0 |
| Aanvullende beveiliging | 38 | 0 |
| Totaal | 113 | 0 |

De laatste regressierun duurde 71,36 milliseconden. Er zijn geen tests overgeslagen.

De tests gebruiken geïsoleerde KV- en R2-mocks. Zij vormen geen bewijs van daadwerkelijke Cloudflare edge-autorisatie of een volledige penetratietest.

### Live API-tests

Het script cloudflare/test-api.sh bevat 48 voorbereide HTTP-tests.

| Testgroep | Aantal |
|---|---:|
| LEGACY | 8 |
| DEMO | 14 |
| DATA authorization | 5 |
| DATA delivery | 18 |
| EXPIRATION | 3 |
| Totaal | 48 |

De Bash-syntaxcontrole en git diff --check zijn geslaagd.

De uitgebreide live tests worden uitgevoerd na deployment van Worker v0.3.0 op Cloudflare TEST. Het script controleert HTTP-statuscodes en is beperkt tot api-test.3dtiles.nl.

### Cumulatieve testresultaten fase 4

| Onderdeel | Geslaagd |
|---|---:|
| Stappen 64 t/m 69 | 2555 |
| Stap 70 — Live baseline v0.2.0 | 8 |
| Stap 70 — Lokale Worker-tests | 113 |
| Totaal | 2676 |

Herhaalde regressieruns worden niet dubbel meegeteld. De 48 voorbereide live tests zijn nog niet opgenomen in dit totaal.

### Openstaande aandachtspunten

- Cloudflare KV-propagatie en daadwerkelijke intrekking van API-keys afzonderlijk verifiëren.
- Volledige databasegestuurde autorisatieketen testen.
- CORS-headers, response-inhoud en daadwerkelijke 3D-rendering live controleren.
- CORS is geen zelfstandige beveiligingsgrens tegen niet-browserclients.
- API-keys in URL-paden mogen niet ongecontroleerd in logging terechtkomen.
- URL-normalisatie kan plaatsvinden vóór padvalidatie; prefix-isolatie blijft essentieel.
- Padvalidatie is geen volledige bestandstype-allowlist. Publicatieprefixes mogen uitsluitend bedoelde bestanden bevatten.
- HTTP Range-ondersteuning is nog niet geïmplementeerd.
- Caching, rate limiting en bescherming tegen overmatig gebruik verder uitwerken.
- Legacy Ommoord-route beoordelen vóór productieacceptatie.
- Tijdelijke testrecords en testdatasets na afronding gecontroleerd opruimen.

### Deploymentstatus

- Lokale implementatie v0.3.0: gereed.
- Lokale regressietests: geslaagd.
- R2 TEST-fixtures: gereed.
- KV TEST-configuratie: voorbereid.
- Live testscript: gereed.
- Cloudflare TEST-deployment: nog uit te voeren.
- Live verificatie: nog uit te voeren.
- Productie: ongewijzigd.

Definitieve acceptatie volgt na deployment, live verificatie en de aanvullende integratie- en beveiligingstests.

### Deployment en live acceptatie Worker v0.3.0

Op 20 december 2026 is Worker v0.3.0 handmatig gedeployed via het Cloudflare Dashboard.

| Eigenschap | Waarde |
|---|---|
| Worker | 3dtilesnederland-api-test |
| Custom domain | api-test.3dtiles.nl |
| Git-commit implementatie | e0b7b99 |
| Actieve deployment | bd2f4e2a |
| Vorige deployment / rollback | ae3491ce |
| Deploymentstatus | Ready |

De bestaande bindings en opslagconfiguratie zijn behouden. Productie is niet gewijzigd.

### Live API-testresultaten

| Testgroep | Geslaagd | Mislukt |
|---|---:|---:|
| LEGACY | 8 | 0 |
| DEMO | 14 | 0 |
| DATA authorization | 5 | 0 |
| DATA delivery | 18 | 0 |
| EXPIRATION | 3 | 0 |
| Totaal | 48 | 0 |

Aanvullende handmatige controles bevestigen:

- DEMO retourneert HTTP 200 met wildcard-CORS.
- DATA retourneert HTTP 200 met de expliciet toegestane origin.
- Beide testtilesets bevatten identieke bestandsinhoud van 909 bytes.
- Content-Type, Content-Length, ETag en Cache-Control zijn gecontroleerd.
- Een verlopen API-key retourneert HTTP 403 met de melding API key expired.
- Cesium Sandcastle 1.148.1 toont de publieke DEMO en beveiligde DATA succesvol.
- Een onbekende API-key met geldig formaat resulteert in HTTP 401 vanuit Cesium Sandcastle.
- 3DCityTour toont de bestaande Ommoord-dataset succesvol met de geautoriseerde TILESETS_API_KEY.
- De Network-tab bevestigt HTTP 200 voor tileset.json, correcte CORS en aanvragen van subtrees en GLB-bestanden.

Bij de eerste uitvoering van het live testscript ontbrak een lokale API-keyvariabele. Na aanvulling van .env zijn alle 48 tests geslaagd. Er waren geen wijzigingen aan de Worker nodig.

Bij de eerste controle vanuit 3DCityTour werd HTTP 403 gerapporteerd. Met de juiste geautoriseerde key is de rendering succesvol bevestigd.

### Definitieve teststand stap 70

| Onderdeel | Geslaagd | Mislukt |
|---|---:|---:|
| Live baseline v0.2.0 | 8 | 0 |
| Lokale Worker-tests | 113 | 0 |
| Live API-tests v0.3.0 | 48 | 0 |
| Totaal stap 70 | 169 | 0 |
| Cumulatief fase 4 | 2724 | 0 |

Handmatige header-, inhouds- en renderingcontroles zijn niet aanvullend meegeteld.

### Acceptatie stap 70

Worker v0.3.0 is technisch geaccepteerd binnen de geteste Cloudflare TEST-scope.

De volledige databasegestuurde autorisatieketen, daadwerkelijke intrekking via synchronisatie, KV-propagatie en aanvullende beveiligingscontroles volgen in stap 71.

De eerder beschreven deployment-aandachtspunten blijven van toepassing voor zover zij nog niet zijn afgehandeld. Rotatie van de gedeeltelijk zichtbare testkey wordt meegenomen bij de gecontroleerde opruimwerkzaamheden.

Productieacceptatie blijft afzonderlijk.

## Stap 71 — End-to-endintegratie en beveiligingscontrole

Afgerond op 20 december 2026.

### End-to-endintegratie

De volledige databasegestuurde autorisatieketen is
succesvol getest met:

scripts/test-api-key-end-to-end.php

De test maakt gebruik van de bestaande services,
een exclusieve synchronisatielock en een geïsoleerde
tijdelijke synchronisatiequeue.

De volgende onderdelen zijn daadwerkelijk geïntegreerd:

- API-keygeneratie en SHA-256-hashing.
- Gebruikers, accounts en abonnementen.
- Origin- en datasetrechten.
- Transactionele synchronisatiequeue.
- Verwerking van superseded synchronisatiejobs.
- Cloudflare KV-synchronisatie.
- Cloudflare Worker v0.3.0.
- R2-objectlevering.
- Live HTTP-autorisatie.
- Gecontroleerde cleanup.

Er is geen handmatige KV-registratie nodig voor
databasegestuurde API-keys.

### Levenscyclus API-key

| Synchronisatieversie | Wijziging | HTTP |
|---:|---|---:|
| 3 | Initiële geautoriseerde toegang | 200 |
| 4 | Origin verwijderen | 403 |
| 5 | Origin herstellen | 200 |
| 6 | Dataset verwijderen | 403 |
| 7 | Dataset herstellen | 200 |
| 8 | API-key deactiveren | 401 |
| 9 | API-key heractiveren | 200 |
| 10 | API-key definitief intrekken | 401 |

Bij iedere wijziging zijn de effectieve configuratie,
synchronisatiequeue, databaseversie, KV-payload en
daadwerkelijke HTTP-response gecontroleerd.

Een definitief ingetrokken API-key kan niet opnieuw
worden geactiveerd.

### Integratietestresultaten

| Testversie | Geslaagd | Mislukt |
|---|---:|---:|
| Fixtures en cleanup | 11 | 0 |
| Cloudflare-integratie | 27 | 0 |
| Dynamische toegangsrechten | 51 | 0 |
| Volledige levenscyclus | 71 | 0 |

De definitieve testversie bevat 71 controles.
De eerdere versies worden niet aanvullend meegeteld
in de formele teststand.

### Beveiligingscontrole

De volgende instellingen zijn gecontroleerd:

- Het lokale .env-bestand is uitgesloten van Git.
- Alleen .env.example wordt gevolgd door Git.
- Correcte Cloudflare TEST-bindings voor KV en R2.
- Custom domain api-test.3dtiles.nl.
- workers.dev uitgeschakeld.
- Preview URLs uitgeschakeld.
- Workers Logs ingeschakeld.
- Invocation logs uitgeschakeld.
- Traces uitgeschakeld.
- Geen externe observability-exports zichtbaar.
- De oude verloren Demo Customer-key is verwijderd.

De vier overige handmatige KV-testrecords blijven
beschikbaar voor de bestaande live regressietests.

### Definitieve regressiecontrole

| Onderdeel | Geslaagd | Mislukt |
|---|---:|---:|
| End-to-endintegratie | 71 | 0 |
| Live Worker-regressietest | 48 | 0 |
| Lokale Worker-regressietest | 113 | 0 |

De lokale Worker-tests bevatten geen overgeslagen tests.

De gesimuleerde KV- en R2-storingen resulteren in
generieke foutmeldingen zonder gevoelige details.

### Cleanup

De tijdelijke databasefixtures, KV-records en
R2-objecten zijn gecontroleerd verwijderd.

De aanvullende databasecontrole bevestigt:

- Geen herkenbare tijdelijke gebruikers.
- Geen herkenbare tijdelijke accounts.
- Geen tijdelijke subscription plans.
- Geen tijdelijke datasets.
- Geen tijdelijke datasetversies.
- Een volledig lege permanente synchronisatiequeue.

De R2 TEST-bucket bevat uitsluitend de verwachte
top-level prefixes:

- buildings_nl/
- demo/
- forests_nl/
- ommoord/
- streetlights_nl/
- trees_nl/

Deze prefixes blijven bewust beschikbaar voor
regressietests en verdere ontwikkeling.

De vier DATA-testdatasets bevatten tijdelijke
Ommoord-testdata en nog geen definitieve landelijke
datasets.

## Stap 72 — Formele acceptatie fase 4

### Definitieve teststand

| Onderdeel | Geslaagd | Mislukt |
|---|---:|---:|
| Stappen 64 t/m 69 | 2555 | 0 |
| Live baseline Worker v0.2.0 | 8 | 0 |
| Lokale Worker-tests v0.3.0 | 113 | 0 |
| Live API-tests v0.3.0 | 48 | 0 |
| Definitieve end-to-endintegratie | 71 | 0 |
| Totaal fase 4 | 2795 | 0 |

Inclusief tussentijdse integratietests en de laatste
herhaalde regressieruns bedraagt het geregistreerde
aantal geslaagde testuitvoeringen 3045.

Handmatige controles zijn niet aanvullend meegeteld.

### Bekende beperkingen en productievoorwaarden

- Cloudflare KV is eventually consistent.
- Intrekking van toegangsrechten is niet gegarandeerd
  onmiddellijk wereldwijd effectief.
- CORS is geen zelfstandige beveiligingsgrens tegen
  niet-browserclients.
- API-keys in URL-paden vereisen zorgvuldige omgang
  met logging en monitoring.
- De gedeeltelijk zichtbare oorspronkelijke
  3DCityTour-testkey moet nog worden geroteerd.
- De Cloudflare KV-beheertoken heeft accountbrede
  KV-rechten. De applicatie beperkt het gebruik tot
  de expliciet geconfigureerde TEST-namespace.
- URL-normalisatie kan voorafgaan aan padvalidatie.
- Publicatieprefixes mogen uitsluitend bedoelde
  bestanden bevatten.
- HTTP Range-ondersteuning is nog niet geïmplementeerd.
- Caching, rate limiting en bescherming tegen
  overmatig gebruik moeten verder worden uitgewerkt.
- De legacy Ommoord-route moet vóór productie worden
  beoordeeld.
- Automatische synchronisatie en reconciliation
  moeten bij deployment operationeel worden ingericht.
- Wijzigingen in abonnementen, accountstatus en
  datasetpublicaties moeten worden aangesloten op
  de synchronisatieketen.
- Definitieve landelijke datasets worden in een
  volgende fase gepubliceerd.
- Productieconfiguratie en productieacceptatie
  worden afzonderlijk uitgevoerd.

### Acceptatiebesluit

Fase 4 is technisch geaccepteerd binnen de geteste
LOCAL- en Cloudflare TEST-scope.

De databasegestuurde API-keygeneratie, autorisatie,
synchronisatie, datasetlevering en volledige
API-keylevenscyclus zijn succesvol end-to-end getest.

De bekende beperkingen blijven expliciete
aandachtspunten voor de volgende ontwikkelfasen
en productieacceptatie.

Deze acceptatie is geen volledige securityaudit
of productieacceptatie.

Productie is gedurende fase 4 niet gewijzigd.

Fase 4 afgerond: 20 december 2026.
