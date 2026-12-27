# 3DTilesNederland

**Auteur:** André Mulder
**Website:** https://3dtilesnederland.nl
**Status:** In ontwikkeling
**Laatste actualisatie:** 17 december 2026

## Doel

3DTilesNederland is een dataplatform en kenniscentrum voor de distributie en toepassing van 3D-geografische datasets op basis van de OGC 3D Tiles-standaard.

Het platform biedt ontwikkelaars, organisaties en andere gebruikers toegang tot 3D Tiles-datasets via een beveiligde API en een abonnementsmodel.

## Ecosysteem

3DTilesNederland maakt deel uit van een breder geografisch ecosysteem.

| Platform | Functie |
|---|---|
| 3dtilesnederland.nl | Data, distributie en kenniscentrum |
| 3dcitytour.nl | Interactieve 3D-visualisatie en Digital Twins |
| zonpotentie.nl | Analyse en toepassing van geografische data |
| bouwpotentie.nl | Toekomstige toepassing |
| groenpotentie.nl | Toekomstige toepassing |

De platformen kunnen samenwerken, maar behouden hun eigen applicatiearchitectuur en verantwoordelijkheden.

## Architectuur

Het platform bestaat uit de volgende technische componenten:

- PHP-backend voor authenticatie, accountbeheer, abonnementen en API-keybeheer.
- MariaDB als centrale bron van waarheid.
- Cloudflare Workers voor beveiligde toegang tot 3D Tiles.
- Cloudflare Workers KV voor gedistribueerde autorisatie.
- Cloudflare R2 voor private datasetopslag.
- Stripe voor toekomstige abonnementsbetalingen.
- Een toekomstig klantportaal voor selfservice en gebruiksstatistieken.

```mermaid
flowchart TD
    U[Gebruiker] --> P[Website en klantportaal]
    P --> B[PHP Backend]
    B --> D[MariaDB]
    B -. Toekomstig .-> S[Stripe]
    B -. Toekomstige synchronisatie .-> K[Workers KV]
    C[3D Tiles Clients] --> W[Cloudflare Worker]
    W --> K
    W --> R[Private R2 Storage]
```

De levering van 3D Tiles vindt plaats via Cloudflare, zonder een MariaDB-query voor ieder tile-request.

De bestaande productieomgeving van 3DCityTour blijft onafhankelijk.

## Datasets

Het initiële aanbod bestaat uit vier landsdekkende datasets.

| Dataset | Datasetcode |
|---|---|
| Gebouwen | `buildings_nl` |
| Bomen | `trees_nl` |
| Lichtmasten | `streetlights_nl` |
| Bossen | `forests_nl` |

De database ondersteunt datasetversies, publicatiestatussen, opslaglocaties en abonnementsrechten.

De datasets zijn nog niet commercieel gepubliceerd via het nieuwe platform.

## Abonnementen

Het initiële abonnementsmodel:

| Abonnement | Prijs per maand | API-toegang |
|---|---:|---|
| FREE | € 0,00 | Nee |
| DATA | € 5,00 | Ja |

Het DATA-abonnement is voorbereid voor toegang tot alle vier datasets.

De database ondersteunt meerdere abonnementstypen, datasetrechten, API-keylimieten en toegestane origins.

Betalingen, definitieve gebruikslimieten en commerciële activering worden in latere ontwikkelfasen gerealiseerd.

## Omgevingen

Het platform maakt onderscheid tussen LOCAL, TEST en PROD.

| Onderdeel | LOCAL | TEST | PROD |
|---|---|---|---|
| Website | localhost | test.3dtilesnederland.nl | 3dtilesnederland.nl |
| Database | `u310942610_3dtiles_local` | `u310942610_3dtiles_test` | `u310942610_3dtiles_prod` |
| Tiles API | api-local.3dtiles.nl | api-test.3dtiles.nl | api.3dtiles.nl |
| Cloudflare Worker | 3dtilesnederland-api-local | 3dtilesnederland-api-test (gepland) | Nog niet ingericht |
| KV-namespace | 3dtilesnederland-api-keys-local | 3dtilesnederland-api-keys-test | Nog niet ingericht |
| R2-opslag | Test bucket | 3dtilesnederland-test | 3dtilesnederland-prod |

LOCAL is de actieve ontwikkelomgeving. Op 27 december 2026 is de bestaande Worker en KV-namespace hernoemd naar LOCAL. Het nieuwe LOCAL-domein is bereikbaar; het oude TEST-domein blijft tijdelijk op LOCAL totdat de nieuwe TEST Worker is ingericht en bestaande referenties zijn gemigreerd. De nieuwe TEST-namespace is leeg. TEST API-keybeheer en PROD zijn nog niet vrijgegeven.

Omgevingen gebruiken afzonderlijke configuratiebestanden,
databasegegevens, sessiecookies en server-side sessieopslag.

De applicatieomgeving wordt onafhankelijk van de HTTP-hostname
geselecteerd.

| Uitvoeringsomgeving | Omgevingsselectie |
|---|---|
| PHP CLI | MIGRATION_ENV, standaard LOCAL |
| PHP developmentserver | Uitsluitend LOCAL |
| Reguliere webserver | DEPLOYMENT_ENV, uitsluitend TEST of PROD |

De HTTP-hostname wordt vervolgens gevalideerd tegen de
toegestane hostnames van de geselecteerde omgeving.

Server-side sessieopslag wordt per omgeving geconfigureerd
via SESSION_SAVE_PATH.

De omgevingsselectie, hostnamevalidatie en sessieopslag
zijn succesvol gevalideerd in LOCAL.

De daadwerkelijke configuratie en isolatie van TEST en PROD
moeten tijdens deployment worden gevalideerd.

## Ontwikkelfasen

| Fase | Onderdeel | Status |
|---|---|---|
| 1 | Cloudflare-infrastructuur | Afgerond |
| 2 | Database foundation | Afgerond |
| 3 | Authenticatie en beveiliging | Afgerond in LOCAL |
| 4 | API-key management | Gereed om te starten |
| 5 | Abonnementen en Stripe | Gepland |
| 6 | Gebruiksstatistieken en monitoring | Gepland |
| 7 | Website en klantportaal | Gepland |
| 8 | Datasetpublicatie | Gepland |
| 9 | Deployment en productie | Gepland |

## Authenticatie en beveiliging

De volgende functionaliteit is geïmplementeerd en getest in LOCAL:

- Gebruikersregistratie.
- Automatische provisioning van persoonlijke accounts.
- E-mailverificatie.
- Opnieuw versturen van verificatie-e-mails.
- Inloggen en uitloggen.
- Sessiebeheer en sessietime-outs.
- CSRF-bescherming.
- Wachtwoordherstel.
- Sessie-invalidatie bij wachtwoordwijzigingen.
- Google OAuth 2.0 en OpenID Connect.
- Expliciete Google-accountkoppeling.
- Auditregistratie.
- Atomaire database-backed rate limiting.
- Permanente sessie-invalidatie bij gebruikerssuspensie.
- Permanente tokeninvalidatie bij gebruikerssuspensie.
- Transactionele bescherming tegen gelijktijdige tokenverzoeken.
- Geautomatiseerde concurrencytests voor authenticatietokens.
- Bescherming van OAuth-transacties tegen onjuiste en ontbrekende states.
- Eenmalige consumptie van geldige OAuth-transacties.
- Automatische verwijdering van verlopen OAuth-transacties bij validatie.
- Aanvullende beveiliging van Google OAuth-callbackresponses.
- Google-authenticatie beperkt tot geverifieerde Gmail- en Google Workspace-adressen.
- Omgevingsselectie onafhankelijk van de HTTP-hostname.
- Expliciete hostnamevalidatie per applicatieomgeving.
- Configureerbare server-side sessieopslag per omgeving.
- Afwijzing van ongeldige sessieopslagconfiguratie.
- Expliciete toegangsbeperkingen voor development-endpoints.
- Validatie van de bescherming van configuratiebestanden.

De geïntegreerde regressie- en beveiligingstests van stap 62.7 zijn succesvol afgerond in LOCAL. De definitieve acceptatie van stap 62.8 is afgerond voor LOCAL. Deploymentvalidatie staat nog open.

## Testresultaten

Laatste validatie: 17 december 2026.

| Onderdeel | Resultaat |
|---|---|
| Authenticatie-regressietests | 134/134 geslaagd bij stap 62.4 |
| Actuele authenticatieregressietests (stap 62.7) | 146/146 geslaagd |
| SQL-parser | 16/16 geslaagd |
| Databaseverbinding en TLS | Geslaagd |
| Accountservice | 10/10 geslaagd |
| Mailtemplates NL/EN (zonder verzending) | Geslaagd |
| Rate limiter concurrency (stap 62.7) | 5 toegestaan, 15 geblokkeerd, 0 fouten |
| Authenticatietoken-controles (stap 62.7) | 84/84 geslaagd |
| HTTP-integratie (stap 62.7) | 9/9 onderdelen afgerond |
| Bescherming interne bestanden (stap 62.7) | 14/14 geslaagd |
| Google OAuth-callbackheaders (stap 62.7) | Geslaagd |
| Google OAuth offline tests | 22/22 geslaagd |
| Google-authenticatietests | 40/40 geslaagd |
| Daadwerkelijke Google-login in LOCAL | Geslaagd |
| HTTP sessie-invalidatie | 9/9 geslaagd |
| Rate-limit concurrencytests | 3/3 geslaagd |
| HTTP rate-limitblokkades | 9/9 geslaagd |
| Authenticatietoken-tests | 7/7 scenario's geslaagd |
| Authenticatietoken workerprocessen | 100, zonder fouten |
| Tokeninvalidatie bij suspensie | Geslaagd |
| Transactionele rollback | Geslaagd |
| Cleanup tijdelijke token-testgegevens | 70 records verwijderd |
| PHP-syntaxcontrole | Geslaagd |
| Git diff whitespacecontrole | Geslaagd voor gevolgde bestanden |
| Omgevingsselectie via PHP CLI | 5/5 geslaagd |
| HTTP-hostnamevalidatie | 5/5 geslaagd |
| Bescherming configuratiebestanden via developmentserver | 8/8 geslaagd |
| Afzonderlijke LOCAL-sessieopslag | Geslaagd |
| Sessiehergebruik en CSRF-tokenbehoud | Geslaagd |
| Afwijzing ongeldige sessiedirectory | Geslaagd |
| Development-router toegangsbeperkingen | 2/2 geslaagd |
| Beoordeling authenticatie-endpoints | 12/12 beoordeeld |

De concurrencytest gebruikt twintig onafhankelijke PHP-processen met een limiet van vijf requests binnen zestig seconden.

Bij alle drie uitvoeringen zijn exact vijf requests toegestaan, vijftien requests geblokkeerd en vijf pogingen geregistreerd.

De Google callback-rate-limitblokkade is getest met vooraf
aangemaakte auditrecords.

Tijdens stap 62.5 is de Google OAuth-beveiliging aanvullend
beoordeeld en aangescherpt.

Ongeldige of ontbrekende OAuth-states vernietigen niet langer
een nog geldige OAuth-transactie. Geldige transacties kunnen
slechts eenmaal worden geconsumeerd.

Google-authenticatie is beperkt tot geverifieerde Gmail-adressen
en Google Workspace-adressen waarvoor Google gezaghebbend is.
Reguliere registratie met andere e-mailadressen blijft mogelijk.

Alle 40 Google-authenticatiecontroles zijn geslaagd, inclusief
22 offline OAuth-controles. Een daadwerkelijke Google-login
met een bestaande gebruiker is succesvol uitgevoerd in LOCAL.

De Google OAuth-beveiligingscontrole is functioneel geaccepteerd
voor LOCAL. De geïntegreerde regressietest met 146 controles is geslaagd.
Validatie van TEST en PROD staat nog open.

De authenticatietoken-tests valideren gelijktijdige
e-mailverificatie, tokenvervanging, wachtwoordherstel,
tokeninvalidatie bij gebruikerssuspensie en transactionele
rollback.

Tijdens de volledige succesvolle uitvoering zijn honderd
workerprocessen gestart. Vijf acties zijn succesvol verwerkt,
95 acties zijn terecht afgewezen en er zijn geen workerfouten
opgetreden.

Tijdens de ontwikkeling is voor de LOCAL-databasegebruiker
een Hostinger-limiet van 500 nieuwe databaseverbindingen per
uur vastgesteld. Na het beschikbaar komen van nieuwe
databaseverbindingen is de volledige test succesvol uitgevoerd.

De authenticatietoken-tests zijn geaccepteerd voor LOCAL.
De geïntegreerde regressietests zijn geslaagd in LOCAL.
De definitieve acceptatie voor LOCAL is afgerond. Validatie van TEST en PROD staat nog open.

Tijdens stap 62.6 zijn de omgevingsconfiguratie,
hostnamevalidatie en server-side sessieopslag aangescherpt.

De developmentserver kan uitsluitend de LOCAL-omgeving
gebruiken. Reguliere webservers vereisen een expliciete
server-side deploymentconfiguratie.

De LOCAL-sessieopslag is verplaatst naar een afzonderlijke
private directory buiten de publieke documentroot.

De omgevingsbeperkingen van alle twaalf authenticatie-endpoints
zijn beoordeeld. De development-router is aanvullend
functioneel getest.

Stap 62.6 is functioneel geaccepteerd voor LOCAL.

De geïntegreerde regressietests zijn afgerond in LOCAL.
De daadwerkelijke deploymentvalidatie van TEST en PROD staat nog open.

Tijdens stap 62.7 zijn uitsluitend twee testprogramma's aangepast:
`test-logout-service.php` en `test-session-timeouts.php`.
Beide gebruiken SESSION_SAVE_PATH voor hun tijdelijke sessiedirectory.
Er waren geen aanvullende applicatiewijzigingen nodig.

## Formele acceptatie fase 3

| Onderdeel | Status |
|---|---|
| Acceptatiedatum | 17 december 2026 |
| Omgeving | LOCAL |
| Referentiecommit geteste implementatie | `8df5604` |
| Functionele acceptatie | Geslaagd |
| Beveiligingsacceptatie | Geslaagd binnen de geteste scenario's |
| Geïntegreerde beveiligingscontrole (stap 62) | Afgerond in LOCAL |
| Productieacceptatie | Open |

Er zijn geen blokkerende aandachtspunten vastgesteld voor de start van fase 4: API-keymanagement en Cloudflare-synchronisatie. De bekende beperkingen en verplichte deploymentcontroles blijven van kracht en zijn vastgelegd in [03-authentication.md](docs/03-authentication.md), paragrafen 17.6 en 19.

De acceptatie is geen onafhankelijke penetratietest of productiecertificering. De authenticatie-endpoints worden pas tijdens gecontroleerde deployment beschikbaar gesteld voor TEST en PROD.

## Technische documentatie

| Document | Onderwerp | Status |
|---|---|---|
| [01-cloudflare-infrastructure.md](docs/01-cloudflare-infrastructure.md) | Cloudflare-infrastructuur en proof of concept | Beschikbaar |
| [02-database-foundation.md](docs/02-database-foundation.md) | Databasearchitectuur, migraties en seeds | Beschikbaar |
| [03-authentication.md](docs/03-authentication.md) | Authenticatie, sessies en beveiliging | Beschikbaar |
| 04-api-key-management.md | API-keys en Cloudflare-synchronisatie | Gepland |
| 05-subscriptions.md | Abonnementen en Stripe | Gepland |
| 06-usage-statistics.md | Gebruiksstatistieken en monitoring | Gepland |
| 07-customer-portal.md | Website en klantportaal | Gepland |
| 08-dataset-publication.md | Datasetpublicatie en versiebeheer | Gepland |
| 09-deployment.md | Deployment en productiebeheer | Gepland |

## Ontwikkelprincipes

- Security by design.
- Gescheiden ontwikkel-, test- en productieomgevingen.
- Geen wachtwoorden, API-keys of secrets in Git.
- Databasewijzigingen via versiebeheerste migraties.
- Geautomatiseerde regressietests.
- Expliciete controle van gebruikersrechten.
- Onafhankelijke distributie van 3D Tiles via Cloudflare.
- Geen ongecontroleerde wijzigingen aan bestaande productie
