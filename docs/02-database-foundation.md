# 3DTilesNederland — Fase 2: Database foundation

**Status:** Afgerond in LOCAL
**Auteur:** André Mulder
**Laatste actualisatie:** 17 december 2026

## 1. Doel

De MariaDB-database vormt de centrale bron van waarheid voor gebruikers, accounts, datasets, abonnementen, API-keys, autorisaties en gebruiksstatistieken.

De databasearchitectuur is onafhankelijk van de bestaande database van 3DCityTour.

De distributie van 3D Tiles vindt plaats via Cloudflare Workers, Workers KV en R2. Hierdoor is geen databasequery nodig voor ieder tile-request.

## 2. Databaseomgevingen

| Omgeving | Database |
|---|---|
| LOCAL | `u310942610_3dtiles_local` |
| TEST | `u310942610_3dtiles_test` |
| PROD | `u310942610_3dtiles_prod` |

LOCAL is ingericht en gevalideerd. TEST en PROD zijn voorzien in de architectuur, maar moeten nog volledig worden ingericht en getest.

### Technische uitgangspunten

- MariaDB.
- UTF-8 via `utf8mb4`.
- InnoDB voor transactionele tabellen.
- UTC voor databasetijdstippen.
- PDO met prepared statements.
- Databaseverbindingen via TLS met certificaatvalidatie.
- Strict SQL mode.
- Afzonderlijke databaseconfiguratie per omgeving.
- Geen databasewachtwoorden in Git.

## 3. Databasearchitectuur

```mermaid
erDiagram
    users ||--o{ user_identities : has
    users ||--o{ auth_tokens : receives
    users ||--o{ account_members : belongs
    users ||--o{ audit_log : generates
    accounts ||--o{ account_members : contains
    accounts ||--|| account_subscriptions : has
    subscription_plans ||--o{ account_subscriptions : defines
    subscription_plans ||--o{ subscription_plan_datasets : grants
    datasets ||--o{ subscription_plan_datasets : included
    datasets ||--o{ dataset_versions : contains
    accounts ||--o{ api_keys : owns
    api_keys ||--o{ api_key_origins : allows
    api_keys ||--o{ api_key_datasets : grants
    datasets ||--o{ api_key_datasets : authorized
    api_keys ||--o{ api_key_sync_queue : synchronizes
    api_keys ||--o{ api_usage_daily : generates
    datasets ||--o{ api_usage_daily : measured
    accounts ||--o{ stripe_webhook_events : receives
```

Het datamodel maakt onderscheid tussen een gebruiker en een account. Hierdoor kunnen toekomstige organisaties meerdere gebruikers bevatten en gezamenlijk abonnementen en API-keys beheren.

## 4. Databasetabellen

### 4.1 Migratie- en seedbeheer

| Tabel | Functie |
|---|---|
| `schema_migrations` | Registratie van uitgevoerde databasemigraties |
| `schema_seeds` | Registratie van uitgevoerde seedbestanden |

### 4.2 Gebruikers en authenticatie

| Tabel | Functie |
|---|---|
| `users` | Gebruikersgegevens, status en authenticatiegegevens |
| `user_identities` | Lokale en externe authenticatie-identiteiten |
| `auth_tokens` | E-mailverificatie en wachtwoordherstel |
| `audit_log` | Beveiligings- en gebruikersactiviteiten |

Ondersteunde gebruikersstatussen:

- `pending`
- `active`
- `suspended`
- `deleted`

Ondersteunde identity providers in het datamodel:

- `local`
- `google`
- `oup`

De lokale en Google-authenticatie zijn geïmplementeerd in fase 3. De OUP-provider is voorbereid in het datamodel, maar nog niet geïmplementeerd.

Wachtwoorden worden uitsluitend als hashes opgeslagen. Verificatie- en wachtwoordhersteltokens worden eveneens gehasht opgeslagen.

Het veld `session_version` ondersteunt centrale invalidatie van gebruikerssessies.

### 4.3 Accounts

| Tabel | Functie |
|---|---|
| `accounts` | Persoonlijke accounts en organisaties |
| `account_members` | Relatie tussen gebruikers en accounts |

Ondersteunde accounttypen:

- `personal`
- `organization`

Ondersteunde gebruikersrollen binnen een account:

- `owner`
- `editor`
- `viewer`

Bij registratie wordt automatisch een persoonlijk account aangemaakt. De gebruiker krijgt de rol `owner`.

Abonnementen en API-keys zijn gekoppeld aan accounts, niet rechtstreeks aan individuele gebruikers.

Organisatiebeheer en uitnodigingen worden in een latere fase gerealiseerd.

### 4.4 Datasets

| Tabel | Functie |
|---|---|
| `datasets` | Datasetcatalogus en algemene metadata |
| `dataset_versions` | Datasetversies en opslaglocaties |

Het datamodel ondersteunt:

- Unieke datasetcodes en UUID's.
- Meertalige namen en beschrijvingen.
- Bronvermeldingen en licenties.
- Datasetstatussen.
- Datasetversies.
- R2-opslaglocaties.
- Entrypoints.
- Bestandsgrootte en objectaantallen.
- Publicatiedatums.
- Een verwijzing naar de actuele datasetversie.

Initiële datasets:

| Datasetcode | Omschrijving |
|---|---|
| `buildings_nl` | Gebouwen in Nederland |
| `trees_nl` | Bomen in Nederland |
| `streetlights_nl` | Lichtmasten in Nederland |
| `forests_nl` | Bossen in Nederland |

De datasets zijn voorbereid met een initiële versie en opslagstructuur.

```text
buildings_nl/current/tileset.json
trees_nl/current/tileset.json
streetlights_nl/current/tileset.json
forests_nl/current/tileset.json
```

De database ondersteunt toekomstig versiebeheer. De daadwerkelijke commerciële datasetpublicatie vindt plaats in fase 8.

### 4.5 Abonnementen

| Tabel | Functie |
|---|---|
| `subscription_plans` | Beschikbare abonnementstypen |
| `account_subscriptions` | Abonnement per account |
| `subscription_plan_datasets` | Datasetrechten per abonnementstype |

Initiële configuratie:

| Eigenschap | FREE | DATA |
|---|---:|---:|
| Maandprijs | € 0,00 | € 5,00 |
| API-toegang | Nee | Ja |
| Maximum API-keys | 0 | 5 |
| Maximum origins per key | 0 | 10 |
| Toegang tot initiële datasets | Geen | 4 |

Deze configuratie is via seedbestanden vastgelegd. De commerciële voorwaarden en gebruikslimieten kunnen nog worden aangepast.

Nieuwe persoonlijke accounts krijgen automatisch een FREE-abonnement.

De database ondersteunt toekomstige Stripe-klanten, Stripe-abonnementen, facturatieperioden, abonnementsstatussen en beëindiging van abonnementen.

De Stripe-integratie zelf wordt gerealiseerd in fase 5.

### 4.6 API-keybeheer

| Tabel | Functie |
|---|---|
| `api_keys` | API-keyregistraties en status |
| `api_key_origins` | Toegestane origins per API-key |
| `api_key_datasets` | Datasetrechten per API-key |

Uitgangspunten:

- API-keys bestaan uit 128 cryptografisch willekeurige bits.
- Base64url-representatie zonder padding: 22 tekens.
- Uitsluitend de SHA-256-hash wordt permanent opgeslagen.
- Een prefix van acht tekens ondersteunt herkenning in het klantportaal.
- API-keys behoren toe aan een account.
- De aanmakende gebruiker wordt geregistreerd.
- API-keys kunnen worden gedeactiveerd of definitief ingetrokken.
- API-keys kunnen een vervaldatum hebben.
- Origins worden afzonderlijk geregistreerd.
- Datasetrechten worden afzonderlijk geregistreerd.

De effectieve autorisatie moet rekening houden met de accountstatus, abonnementsrechten, API-keystatus, vervaldatum en toegestane datasets en origins.

De automatische generatie en distributie van API-keys wordt gerealiseerd in fase 4.

### 4.7 Cloudflare-synchronisatie

| Tabel | Functie |
|---|---|
| `api_key_sync_queue` | Transactionele wachtrij voor Cloudflare KV-synchronisatie |

De tabel `api_keys` bevat aanvullende synchronisatiegegevens:

- `sync_version`
- `synced_version`
- `last_synced_at`

Het ontwerp volgt het transactional outbox-principe.

```mermaid
flowchart LR
    A[API-key wijziging] --> B[MariaDB transactie]
    B --> C[API-key registratie]
    B --> D[Sync queue]
    D --> E[Toekomstig sync proces]
    E --> F[Cloudflare Workers KV]
    F --> G[Cloudflare Worker]
```

De API-keywijziging en de bijbehorende wachtrijregistratie moeten binnen dezelfde databasetransactie worden opgeslagen.

De synchronisatiewachtrij ondersteunt:

- Versiebeheer.
- Statusregistratie.
- Retries.
- Uitgestelde nieuwe pogingen.
- Worker-locking.
- Foutregistratie.
- Afhandeling van achterhaalde synchronisatieopdrachten.

MariaDB blijft de bron van waarheid. Cloudflare KV bevat de gedistribueerde autorisatiegegevens.

De synchronisatieservice is nog niet geïmplementeerd.

Cloudflare KV is eventually consistent. Het intrekken van API-rechten is daarom niet noodzakelijk onmiddellijk wereldwijd effectief.

### 4.8 Gebruiksstatistieken

| Tabel | Functie |
|---|---|
| `api_usage_daily` | Dagelijkse gebruiksstatistieken |
| `api_usage_import_runs` | Registratie van statistiekimports |

De database is voorbereid voor statistieken per account, API-key, dataset en UTC-datum.

Ondersteunde statistieken:

- Aantal requests.
- Succesvolle requests.
- Client errors.
- Server errors.
- Cache hits.
- Cache misses.
- R2-leesoperaties.
- Geleverde bytes.
- Indicatie of gegevens geschat zijn.

Cloudflare Analytics Engine is voorzien als toekomstige gegevensbron.

Geschatte gebruiksstatistieken zijn niet zonder aanvullende maatregelen geschikt voor exacte realtime quota.

De verzameling, import en presentatie van gebruiksstatistieken wordt gerealiseerd in fase 6.

###