# 3DTilesNederland — fase 4: API-keymanagement

**Datum:** 17 december 2026  
**Status:** ontwerp vastgesteld; implementatie en acceptatie open.  
**Uitgangspunt:** fase 3 geaccepteerd voor LOCAL, commit `fbd56fb`. Productieacceptatie is nog niet uitgevoerd.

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

KV Key = SHA-256-hash. Voorgestelde Value (fictief voorbeeld):

```json
{
  "account_id": 5,
  "api_key_id": 12,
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
| 63 | Inventarisatie en technische aanpak | Ontwerp vastgelegd; commit nog te bevestigen |
| 64 | API-keygeneratie en veilige opslag | Open |
| 65 | Account- en abonnementsautorisatie | Open |
| 66 | API-keyservice en beheerendpoints | Open |
| 67 | Origin- en datasetrechten | Open |
| 68 | Cloudflare KV-integratie | Open |
| 69 | Synchronisatie, retries en reconciliatie | Open |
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

Nog geen nieuwe tests uitgevoerd tijdens stap 63. Formele acceptatie volgt bij stap 72; productieacceptatie blijft afzonderlijk.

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
