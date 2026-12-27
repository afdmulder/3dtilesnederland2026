# 3DTilesNederland — fase 1

**Status:** proof of concept afgerond op 14 december 2026. Worker v0.2.0; API-pad v1. Auteur/project: André Mulder / 3DTilesNederland.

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

## Doel en architectuur (historische fase 1)

Commerciële levering van 3D Tiles vanuit private opslag, met individuele klantrechten. Geen wijzigingen aan de bestaande PHP/MariaDB-backend van 3DCityTour in deze fase.

```mermaid
flowchart LR
    A[3DCityTour] --> W[Cloudflare Worker]
    B[Cesium] --> W
    W --> K[Workers KV: key hash en rechten]
    W --> R[Private R2: tiles]
```

De Worker controleert Origin, keyformaat, SHA-256-hash, actieve status, toegestane origins, vervaldatum en datasetrechten voordat R2 wordt benaderd. Relatieve tile-URI's behouden de API-key in het pad.

## Cloudflare-configuratie (historisch, vóór hernoeming)

| Onderdeel | Testconfiguratie |
|---|---|
| Worker | `3dtilesnederland-api-test` |
| Custom domain | `api-test.3dtiles.nl` |
| workers.dev en preview URL | Uitgeschakeld |
| R2 bucket | `3dtilesnederland-test` |
| R2 storage | Standard, Automatic Western Europe, public access disabled |
| R2 binding | `TILESETS_BUCKET` |
| KV namespace | `3dtilesnederland-api-keys-test` (Standard) |
| KV binding | `API_KEYS` |
| Oude secret | `TEST_API_KEY` verwijderd |
| Observability | Logs aan, invocation logs uit, traces uit |

Bestaande `data.3dtiles.nl` en 3DCityTour-buckets blijven ongemoeid. Toekomstig productiedomein: `api.3dtiles.nl`; toekomstige bucket: `3dtilesnederland-prod`. Niet ingericht in fase 1.

## Herinstallatie

1. Maak de private R2-bucket aan en upload de Ommoord-dataset met behoud van paden: `ommoord/tileset.json`, `ommoord/content/`, `ommoord/subtrees/`.
2. Maak de KV-namespace en Worker aan. Plaats `worker.js` als ES-module in de Worker-editor. Voeg beide bindings toe en deploy.
3. Voeg het custom domain toe binnen de Cloudflare-zone `3dtiles.nl`. Schakel workers.dev en preview URL uit. Controleer observability-instellingen; log geen URL's of keys.
4. Maak twee afzonderlijke klantregistraties zoals hieronder. Test voordat je verdere wijzigingen uitvoert.

## Klantregistratie

Genereer per klant 16 cryptografisch willekeurige bytes, base64url zonder padding (22 tekens). Bewaar de ruwe key veilig; plaats alleen de hash als KV Key.

```bash
API_KEY=$(openssl rand -base64 16 | tr '+/' '-_' | tr -d '=\n')
printf '%s' "$API_KEY" | shasum -a 256 | awk '{print $1}'
```

In Workers KV → namespace → KV Pairs: Key = bovenstaande SHA-256-hash (64 lowercase hex tekens); Value = JSON. Gebruik `kv-example.json` voor klant 2. Voor klant 1 gebruik je user_id 1, name `3DCityTour API Test`, active true, allowed_datasets `["ommoord"]`, expires_at null en origins:

```json
["https://sandcastle.cesium.com", "https://3dcitytour.nl", "https://test.3dcitytour.nl", "http://localhost:5173"]
```

`expires_at` is null of een ISO 8601 UTC-tijdstip. Een ongeldige datum wordt geweigerd. `active` moet boolean true zijn. Origins worden exact vergeleken, inclusief schema en poort. Geen wildcard.

## API-contract (historische domeinnaam; LOCAL gebruikt nu api-local.3dtiles.nl)

`https://api-test.3dtiles.nl/v1/<API_KEY>/<dataset>/<bestand>`

GET, HEAD en OPTIONS ondersteund. 200 bij succes, 204 bij toegestane OPTIONS, 400 ongeldig pad, 401 ongeldige/inactieve key, 403 ontbrekende of verboden origin/dataset/verlopen key, 404 ontbrekend object, 405 verboden methode, 500 interne fout. Bij vroege autorisatiefouten ontbreken CORS-headers; browsers kunnen daarom een CORS-fout tonen in plaats van de HTTP-status. Range staat in de CORS-headers maar byte-range responses zijn nog niet geïmplementeerd.

## Testprocedure (historische POC; gebruik nu LOCAL-domein)

Kopieer `.env.example` naar `.env`, vul beide keys in en voer `chmod 600 .env` uit. Gebruik geen VITE_-prefix. Voer `bash test-api.sh` uit. Het script doet uitsluitend leesrequests en toont statuscodes, geen keys. Beide registraties moeten actief en niet verlopen zijn. De test verwacht de hierboven beschreven rechten en datasetstructuur.

Handmatige test: wijzig alleen klant 2 naar active false; verwacht 401 bij toegestane origin. Herstel true; verwacht 200. Zet expires_at op een datum in het verleden; verwacht 403 `API key expired`. Herstel null en controleer opnieuw 200. KV-propagatie kan circa 60 seconden of langer duren; geen harde bovengrens.

### 3DCityTour

Voeg een 3D Tiles-laag toe met URL `https://api-test.3dtiles.nl/v1/<KEY_1>/ommoord/tileset.json`. Gebruik localhost:5173. Controleer JSON, GLB en subtree requests in Network. Key 2 moet hier geweigerd worden.

### Cesium Sandcastle

Open https://sandcastle.cesium.com/ en voer uit (vervang placeholder lokaal):

```js
const viewer = new Cesium.Viewer('cesiumContainer');
const tileset = await Cesium.Cesium3DTileset.fromUrl('https://api-test.3dtiles.nl/v1/<KEY_2>/ommoord/tileset.json');
viewer.scene.primitives.add(tileset);
await viewer.zoomTo(tileset);
```

Publiceer of deel geen voorbeeld met echte keys.

## Vastgelegde resultaten (14 december 2026)

Door André uitgevoerd en bevestigd: klant 2 toegestane origin 200, verboden origin 403, verboden dataset 403; klant 1 200; blokkeren 401, heractiveren 200, verlopen 403. Beide viewers tonen Ommoord; klant 2 wordt geweigerd in 3DCityTour localhost. Na verwijdering van de oude secret blijft Ommoord zichtbaar. De aanvullende smoke-testgevallen in dit pakket zijn niet opnieuw live uitgevoerd bij het samenstellen van dit archief.

## Beperkingen en vervolg

- Browserkeys zijn zichtbaar en Origin kan buiten de browser worden nagebootst. Hashing beschermt opgeslagen keys, niet de key in de URL. Vermijd URL-logging en roteer gelekte keys.
- KV is eventually consistent; blokkering is niet onmiddellijk. Reeds gedownloade data kan niet worden teruggenomen.
- Geen edge caching, rate limiting, quota, byte ranges of gebruiksstatistieken in deze versie. `Cache-Control: no-store` is bewust gekozen voor de POC.
- Voor productie: test padnormalisatie, metadata/headers, preflight, foutafhandeling, belasting en kosten; bepaal abuse controls en cachebeleid met autorisatie vóór cache-hit.
- Fase 2: MariaDB als bron van waarheid, PHP genereert keys en synchroniseert hashes en rechten via een beperkt Cloudflare API-token. Geen databasequery per tile. Voorzie retries/outbox en reconciliatie.
- Daarna: klantportaal, quota/statistieken, website, abonnementen en aparte productieomgeving.

## Archief en rollback

De Worker-broncode is een functioneel getrouwe reconstructie van de besproken v0.2.0, met opmaak en Engelse comments; niet rechtstreeks geëxporteerd uit Cloudflare. Vergelijk met de actieve deployment voordat je opnieuw deployt. Bij rollback naar v0.1.0 is de oude secret opnieuw nodig. Deze ZIP bevat geen echte keys, tokens, datasets of v0.1.0-broncode.

Documentatie: https://developers.cloudflare.com/kv/concepts/how-kv-works/ en https://developers.cloudflare.com/r2/api/workers/workers-api-reference/.
