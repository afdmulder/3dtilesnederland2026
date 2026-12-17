# 3DTilesNederland — Fase 3: Authenticatie en beveiliging

**Status:** Afgerond en geaccepteerd in LOCAL; productieacceptatie open
**Auteur:** André Mulder
**Laatste actualisatie:** 17 december 2026

## 1. Doel

De authenticatielaag verzorgt veilige toegang tot het platform, gebruikersregistratie, accountprovisioning, sessiebeheer, wachtwoordherstel en externe authenticatie.

De implementatie is onafhankelijk van het bestaande authenticatiemechanisme van 3DCityTour.

De authenticatielaag vormt de basis voor het toekomstige klantportaal, abonnementenbeheer en API-keybeheer.

## 2. Technische architectuur

- PHP 8.3.
- MariaDB.
- PDO met prepared statements.
- Composer voor dependency management.
- PHPMailer voor transactionele e-mails.
- Google API Client voor Google OAuth 2.0 en OpenID Connect.
- Server-side PHP-sessies.
- JSON-gebaseerde API-endpoints.
- Database-backed auditregistratie en rate limiting.

```mermaid
flowchart TD
    U[Gebruiker] --> A[Account API]
    A --> C[CSRF Protection]
    A --> R[Rate Limiter]
    A --> S[Authentication Services]
    S --> D[MariaDB]
    S --> M[Mail Service]
    S --> G[Google OAuth]
    S --> P[PHP Session]
    R --> D
```

## 3. API-endpoints

De authenticatie-endpoints bevinden zich in `api/account/`.

| Endpoint | Methode | Functie |
|---|---|---|
| `csrf.php` | GET | CSRF-token verkrijgen |
| `register.php` | POST | Gebruikersregistratie |
| `verify-email.php` | GET, POST | E-mailverificatie |
| `resend-verification.php` | POST | Nieuwe verificatie-e-mail aanvragen |
| `login.php` | POST | Lokale authenticatie |
| `logout.php` | POST | Sessie beëindigen |
| `me.php` | GET | Actuele geauthenticeerde gebruiker |
| `forgot-password.php` | POST | Wachtwoordherstel aanvragen |
| `reset-password.php` | GET, POST | Nieuw wachtwoord instellen |
| `google-login.php` | GET, POST | Google-authenticatie starten |
| `google-callback.php` | GET | Google OAuth-response verwerken |
| `google-link.php` | POST | Google-identiteit koppelen |

De tijdelijke HTML-formulieren voor verificatie, wachtwoordherstel en Google-authenticatie worden later geïntegreerd in het klantportaal.

### 3.1 API-responses

Succesvolle JSON-responses volgen de structuur:

```json
{
  "ok": true,
  "data": {}
}
```

Foutresponses volgen de structuur:

```json
{
  "ok": false,
  "error": {
    "code": "ERROR_CODE",
    "message": "Error message."
  }
}
```

De API gebruikt passende HTTP-statuscodes, waaronder 200, 202, 303, 400, 401, 403, 405, 409, 413, 415, 429, 500 en 503.

Interne foutdetails worden niet teruggegeven aan de gebruiker.

## 4. Gebruikersregistratie

Nieuwe gebruikers kunnen zich registreren met een e-mailadres en wachtwoord.

### Wachtwoordbeleid

- Minimaal twaalf tekens.
- Maximaal 72 UTF-8-bytes vanwege bcrypt.
- Veilige wachtwoordhashing.
- Geen permanente opslag van onversleutelde wachtwoorden.
- Automatische rehashing tijdens login wanneer nodig.

### Accountprovisioning

Bij registratie worden binnen een samenhangende databasetransactie aangemaakt:

- Gebruiker met status `pending`.
- Lokale authenticatie-identiteit.
- Persoonlijk account.
- Accountlidmaatschap met rol `owner`.
- FREE-abonnement.
- E-mailverificatietoken.
- Relevante auditrecords.

De gebruiker krijgt pas toegang nadat het e-mailadres succesvol is geverifieerd.

### Transactionele foutafhandeling

De registratie-endpoint controleert bij foutafhandeling of
nog een actieve databasetransactie aanwezig is voordat een
rollback wordt uitgevoerd.

Hiermee wordt voorkomen dat een aanvullende rollback-exception
de oorspronkelijke fout overschrijft wanneer de transactie
niet meer actief is.

## 5. E-mailverificatie

E-mailverificatie maakt gebruik van cryptografisch willekeurige tokens.

| Eigenschap | Configuratie |
|---|---|
| Tokenentropie | 256 bits |
| Permanente opslag | SHA-256-hash |
| Geldigheidsduur | 24 uur |
| Hergebruik | Niet toegestaan |

Een succesvolle verificatie:

- Controleert de geldigheid van het token.
- Controleert de gebruikersstatus.
- Markeert het token als gebruikt.
- Registreert het verificatietijdstip.
- Activeert de gebruiker.
- Registreert een audit-event.

E-mailverificatie leidt niet automatisch tot een geauthenticeerde sessie.

### Opnieuw versturen

Gebruikers kunnen een nieuwe verificatie-e-mail aanvragen.

De implementatie ondersteunt:

- Cooldown tussen aanvragen.
- Rate limiting.
- Ongeldig maken van eerdere verificatietokens.
- Generieke responses om accountenumeratie te beperken.
- Geen nieuwe verificatietokens voor actieve of gesuspendeerde gebruikers.

## 6. Transactionele e-mails

Transactionele e-mails worden verzonden via PHPMailer en SMTP.

De mailservice ondersteunt:

- HTML- en plain-textberichten.
- Nederlandstalige en Engelstalige templates.
- UTF-8.
- SMTP-authenticatie.
- TLS-certificaatvalidatie.
- SMTPS en STARTTLS.
- Configureerbare verbindingstime-outs.

De SMTP-configuratie wordt via omgevingsvariabelen geladen.

SMTP-wachtwoorden worden niet opgeslagen in Git.

Geïmplementeerde e-mailtypen:

- E-mailverificatie.
- Wachtwoordherstel.

## 7. Lokale authenticatie

Lokale authenticatie controleert:

- E-mailadres.
- Wachtwoordhash.
- Gebruikersstatus.
- E-mailverificatiestatus.
- Rate limit.

Onbekende gebruikers en onjuiste wachtwoorden krijgen dezelfde generieke foutmelding.

Bij succesvolle authenticatie:

- Wordt de sessie-ID vernieuwd.
- Wordt het CSRF-token vernieuwd.
- Wordt de actuele `session_version` opgeslagen in de sessie.
- Worden loginstatistieken bijgewerkt.
- Wordt een audit-event geregistreerd.

## 8. Sessiebeheer

Authenticatiesessies worden server-side beheerd met PHP-sessies.

### 8.1 Sessieconfiguratie

| Eigenschap | Configuratie |
|---|---|
| Idle timeout | 3.600 seconden |
| Absolute timeout | 86.400 seconden |
| Cookie HttpOnly | Ja |
| Cookie SameSite | Lax |
| Cookie Secure | Vereist buiten lokale HTTP-ontwikkeling |
| Strict session mode | Ingeschakeld |
| Session-ID in URL | Niet toegestaan |
| Session storage handler | files |
| Session storage directory | SESSION_SAVE_PATH |
| Session garbage collection lifetime | 86.400 seconden |

De omgevingen gebruiken afzonderlijke cookienamen:

| Omgeving | Cookienaam |
|---|---|
| LOCAL | `3DTILESNL_LOCAL` |
| TEST | `3DTILESNL_TEST` |
| PROD | `3DTILESNL_PROD` |

Tijdens stap 62.6 is afzonderlijke server-side sessieopslag
per omgeving geïmplementeerd.

De opslaglocatie wordt geconfigureerd via SESSION_SAVE_PATH.

De LOCAL-sessieopslag is succesvol gevalideerd.
De daadwerkelijke isolatie tussen TEST en PROD moet nog
worden gevalideerd tijdens deployment.

### 8.2 Sessievalidatie

Bij het ophalen van de actuele gebruiker worden gecontroleerd:

- Aanwezigheid van authenticatiegegevens.
- Idle timeout.
- Absolute timeout.
- Bestaan van de gebruiker.
- Actieve gebruikersstatus.
- E-mailverificatie.
- Overeenkomst tussen de opgeslagen en actuele `session_version`.

Een ongeldige sessie verliest zijn authenticatiegegevens.

### 8.3 Sessie-invalidatie

De database bevat het veld `users.session_version`.

Bij het verhogen van deze waarde worden bestaande authenticatiesessies ongeldig zodra zij opnieuw worden gevalideerd.

Deze functionaliteit wordt toegepast bij wachtwoordherstel.

Permanente sessie-invalidatie bij gebruikerssuspensie is geïmplementeerd tijdens stap 62.3.

Hiervoor is `lib/UserStatusService.php` geïntroduceerd.

De service ondersteunt twee statuswijzigingen:

| Methode | Statuswijziging | Session version |
|---|---|---|
| `UserStatusService::suspend()` | active → suspended | Verhoogd met 1 |
| `UserStatusService::reactivate()` | suspended → active | Ongewijzigd |

Beide methoden vereisen een actieve databasetransactie. De betreffende gebruikersrecord wordt vergrendeld met `SELECT ... FOR UPDATE`.

De statuswijziging, eventuele verhoging van de session version en auditregistratie worden binnen dezelfde transactie uitgevoerd.

Herhaalde verzoeken voor dezelfde doelstatus veroorzaken geen aanvullende statuswijzigingen, verhogingen van de session version of auditrecords.

Heractivering vereist een geverifieerd e-mailadres.

Een sessie die tijdens een suspensie niet wordt gebruikt, blijft ook na heractivering ongeldig. De oorspronkelijke session version komt namelijk niet meer overeen met de actuele waarde in de database.

Deze werking is gevalideerd met 22 geautomatiseerde servicetests en negen HTTP-controles met drie onafhankelijke authenticatiesessies.

#### Tokeninvalidatie bij gebruikerssuspensie

Tijdens stap 62.4 is UserStatusService uitgebreid met
permanente invalidatie van openstaande authenticatietokens.

Bij suspensie worden alle nog geldige, ongebruikte
authenticatietokens van de betreffende gebruiker ongeldig
gemaakt door hun vervaldatum op het actuele UTC-tijdstip
in te stellen.

De volgende wijzigingen worden binnen dezelfde
databasetransactie uitgevoerd:

- Wijziging van de gebruikersstatus.
- Verhoging van de session version.
- Invalidatie van openstaande authenticatietokens.
- Registratie van het audit-event.

De auditmetadata bevat tevens het aantal ongeldig gemaakte
tokens.

Heractivering maakt eerder ongeldig gemaakte tokens niet
opnieuw geldig.

Bij een transactionele rollback worden de oorspronkelijke
gebruikersstatus, session version, tokenvervaldatum en
auditregistratie hersteld.

### 8.4 Uitloggen

Uitloggen beëindigt de actuele sessie.

De implementatie verwijdert:

- Authenticatiegegevens.
- CSRF-gegevens.
- Server-side sessie.
- Sessiecookies.

Andere onafhankelijke sessies blijven bij een normale logout geldig.

### 8.5 Server-side sessieopslag

PHP gebruikt bestandssessies voor tijdelijke
server-side sessiegegevens.

De opslag bevat onder andere:

- Authenticatiegegevens.
- Session version.
- Sessietijdstippen.
- CSRF-tokens.
- Tijdelijke Google OAuth-transacties.

Permanente gebruikersgegevens, accounts, abonnementen
en API-keys worden niet in deze sessieopslag bewaard.

De opslaglocatie wordt per omgeving ingesteld via:

```ini
SESSION_SAVE_PATH=
```

De directory moet bestaan, absoluut en schrijfbaar zijn. In LOCAL is de private sessiedirectory buiten de publieke documentroot gevalideerd met directoryrechten 700 en sessiebestandsrechten 600.

## 9. CSRF-bescherming

De API gebruikt server-side CSRF-tokens voor muterende accountrequests.

| Eigenschap | Configuratie |
|---|---|
| Tokenentropie | 256 bits |
| Representatie | 64 hexadecimale tekens |
| Opslag | Server-side sessie |
| HTTP-header | `X-CSRF-Token` |

De tijdelijke Google-loginpagina gebruikt een CSRF-token in het POST-formulier.

CSRF-tokens worden vernieuwd bij relevante wijzigingen van de authenticatiestatus.

Ontbrekende of ongeldige CSRF-tokens leiden tot HTTP 403 met foutcode `INVALID_CSRF_TOKEN`.

## 10. Wachtwoordherstel

Wachtwoordherstel bestaat uit twee stappen:

1. Een wachtwoordherstelverzoek indienen.
2. Een nieuw wachtwoord instellen met een geldig hersteltoken.

### Tokenconfiguratie

| Eigenschap | Configuratie |
|---|---|
| Tokenentropie | 256 bits |
| Permanente opslag | SHA-256-hash |
| Geldigheidsduur | 60 minuten |
| Hergebruik | Niet toegestaan |

De implementatie ondersteunt:

- Generieke responses voor herstelverzoeken.
- Cooldown en rate limiting.
- Ongeldig maken van eerdere hersteltokens.
- Controle van gebruikersstatus en lokale authenticatie.
- Validatie van het nieuwe wachtwoord.
- Transactionele verwerking.
- Auditregistratie.

Bij succesvol wachtwoordherstel wordt de `session_version` verhoogd. Hierdoor worden eerder uitgegeven authenticatiesessies ongeldig.

De gebruiker wordt niet automatisch ingelogd.

### Transactionele bescherming en locking

De services voor e-mailverificatie, tokenvervanging en
wachtwoordherstel vereisen een actieve databasetransactie.

De bestaande implementatie is tijdens stap 62.4 beoordeeld
op lockingvolgorde, tokenconsumptie en gelijktijdige
gebruikersstatuswijzigingen.

De belangrijkste uitgangspunten zijn:

- De gebruikersrecord wordt vergrendeld voordat bestaande
  tokens worden gewijzigd.
- De actuele gebruikersstatus wordt binnen de transactie
  gecontroleerd.
- Een token wordt alleen geconsumeerd wanneer het nog geldig
  en ongebruikt is.
- Cooldown en tokenvervanging worden transactioneel verwerkt.
- Wachtwoordwijziging, sessie-invalidatie, tokenconsumptie
  en auditregistratie vormen één samenhangende transactie.
- Transactionele e-mails worden pas na een succesvolle
  commit verzonden.

Bij gelijktijdige verzoeken voor dezelfde gebruiker worden
de relevante wijzigingen geserialiseerd door de database.

De bestaande lockingimplementatie is behouden. De
aanvullende implementatiewijzigingen betreffen veilige
rollback bij registratie en tokeninvalidatie bij
gebruikerssuspensie.

## 11. Google OAuth 2.0 en OpenID Connect

Google-authenticatie gebruikt de server-side Authorization Code Flow met PKCE.

```mermaid
sequenceDiagram
    participant U as Gebruiker
    participant A as Account API
    participant G as Google
    participant D as MariaDB

    U->>A: Start Google login
    A->>A: Generate state, nonce and PKCE
    A-->>U: Redirect to Google
    U->>G: Authenticate
    G-->>U: Authorization code
    U->>A: OAuth callback
    A->>A: Validate state
    A->>G: Exchange authorization code
    G-->>A: ID token
    A->>A: Validate identity
    A->>D: Resolve or provision user
    A->>A: Establish session
    A-->>U: Redirect
```

### 11.1 OAuth-beveiliging

De implementatie gebruikt:

- Cryptografisch willekeurige state.
- Eenmalige OAuth-transacties.
- Nonce-validatie.
- PKCE met SHA-256.
- Een OAuth-transactiegeldigheid van vijf minuten.
- Server-side authorization code exchange.
- Een vooraf geconfigureerde redirect URI.
- Validatie van ID-tokenhandtekening.
- Validatie van issuer en audience.
- Validatie van vervaldatum.
- Controle van de Google subject identifier.
- Controle van `email_verified`.

Google-clientsecrets worden uitsluitend server-side gebruikt.

Google access tokens en ID-tokens worden niet permanent opgeslagen voor de huidige authenticatiefunctie.

### 11.2 Nieuwe Google-gebruikers

Bij succesvolle Google-authenticatie kan een nieuw gebruikersaccount worden aangemaakt.

Hierbij worden aangemaakt:

- Actieve gebruiker.
- Google-identiteit.
- Persoonlijk account.
- Owner-lidmaatschap.
- FREE-abonnement.

Een Google-only gebruiker heeft geen lokaal wachtwoord.

### 11.3 Bestaande gebruikers

Terugkerende Google-gebruikers worden geïdentificeerd op basis van hun Google subject identifier.

Een overeenkomend e-mailadres leidt niet automatisch tot koppeling met een bestaand lokaal account.

### 11.4 Expliciete accountkoppeling

Voor het koppelen van een Google-identiteit aan een bestaand lokaal account zijn vereist:

- Een geldige geauthenticeerde sessie.
- Een geldig CSRF-token.
- Herbevestiging van het lokale wachtwoord.
- Overeenkomst van het e-mailadres.
- Een geldige OAuth-transactie.
- Een ongewijzigde session version.
- Een actieve gebruikersstatus.
- Een Google-identiteit die niet aan een andere gebruiker gekoppeld is.

De oorspronkelijke lokale authenticatiemethode blijft beschikbaar na een succesvolle koppeling.

De positieve accountkoppeling is getest op serviceniveau. Een volledige interactieve koppeling met een tweede Google-account moet nog worden gevalideerd.

### 11.5 Omgevingsconfiguratie

Google-authenticatie is momenteel uitsluitend geactiveerd voor LOCAL.

De lokale redirect URI is:

```text
http://127.0.0.1:8080/api/account/google-callback.php
```

Afzonderlijke OAuth-configuraties voor TEST en PROD zijn voorzien, maar nog niet operationeel gevalideerd.

### 11.6 Validatie en consumptie van OAuth-transacties

Tijdens stap 62.5 is de verwerking van OAuth-transacties
in GoogleOAuthService aangescherpt.

De implementatie hanteert de volgende uitgangspunten:

- Een OAuth-transactie is vijf minuten geldig.
- Een ontbrekende state leidt tot afwijzing van het verzoek.
- Een onjuiste state leidt tot afwijzing van het verzoek.
- Een ontbrekende of onjuiste state vernietigt geen nog
  geldige OAuth-transactie.
- Een verlopen OAuth-transactie wordt bij validatie verwijderd.
- Een geldige state leidt tot eenmalige consumptie van
  de OAuth-transactie.
- Hergebruik van een geconsumeerde state wordt afgewezen.

De state wordt gevalideerd voordat de authorization code
wordt uitgewisseld met Google.

### 11.7 Betrouwbaarheid van Google-e-mailadressen

Google-authenticatie vereist een geverifieerd e-mailadres
waarvoor Google gezaghebbend is.

| Type e-mailadres | Voorwaarde | Toegestaan |
|---|---|---|
| Gmail | email_verified is true | Ja |
| Google Workspace | email_verified is true en hd is aanwezig en niet leeg | Ja |
| Extern e-mailadres | Geen geldige hd-claim | Nee |
| Ongeverifieerd e-mailadres | email_verified is niet true | Nee |

De controle wordt uitgevoerd in GoogleOAuthService::claims(),
nadat de overige verplichte identity claims zijn gevalideerd.

Deze beperking geldt voor nieuwe Google-gebruikers,
terugkerende Google-gebruikers en expliciete accountkoppeling.

Gebruikers met externe e-mailadressen kunnen zich blijven
registreren via de reguliere registratieprocedure met
e-mailverificatie en wachtwoord.

Ondersteuning van externe Google-e-mailadressen met een
aanvullende eigen verificatieprocedure valt buiten de
huidige implementatie.

Deze beperking is een bewuste ontwerpbeslissing.

### 11.8 Beveiliging van callbackresponses

De Google OAuth-callback is tijdens stap 62.5 aangescherpt.

De callback stelt de volgende HTTP-responseheaders in:

| Header | Waarde |
|---|---|
| Referrer-Policy | no-referrer |
| Cache-Control | no-store |

Na succesvolle authenticatie wordt de server-side sessie
opgeslagen en afgesloten.

Vervolgens wordt een HTTP 303-redirect naar het endpoint
me.php uitgevoerd en wordt de verdere scriptuitvoering
expliciet beëindigd.

Hiermee wordt het risico op ongewenste caching en verspreiding
van OAuth-gerelateerde URL-gegevens beperkt.

De succesvolle en ongeldige callbackresponses zijn tijdens stap 62.7 in LOCAL gevalideerd. De uiteindelijke responseheaders en serverlogging moeten tijdens deployment opnieuw worden gecontroleerd.

## 12. Auditregistratie

Beveiligingsrelevante gebeurtenissen worden geregistreerd in `audit_log`.

Een auditrecord kan bevatten:

- Eventtype.
- Gebruikers-ID.
- Entiteitstype.
- Entiteit-UUID.
- IP-adres.
- User agent.
- Aanvullende metadata.
- UTC-tijdstip.

Voorbeelden van geregistreerde gebeurtenissen:

- Registratiepogingen.
- Gebruikersregistratie.
- Accountprovisioning.
- E-mailverificatie.
- Loginpogingen.
- Succesvolle authenticatie.
- Logout.
- Wachtwoordherstel.
- Google-authenticatiepogingen.
- Google-accountkoppeling.

Wachtwoorden, ruwe tokens, authorization codes en clientsecrets mogen niet worden opgenomen in auditmetadata.

Een definitief auditretentiebeleid moet nog worden vastgesteld.

## 13. Atomaire rate limiting

De authenticatie-endpoints gebruiken een atomaire database-backed rate limiter.

De oorspronkelijke niet-atomaire implementatie is vervangen om te voorkomen dat gelijktijdige requests de ingestelde limiet kunnen overschrijden.

### 13.1 Implementatie

De implementatie bevindt zich in:

```text
lib/RateLimiter.php
```

Beschikbare methoden:

| Methode | Functie |
|---|---|
| `countRecent()` | Recente auditrecords tellen |
| `isLimited()` | Controleren of een limiet bereikt is |
| `tryRegisterAttempt()` | Atomaire controle en registratie |
| `enforceAndRegister()` | HTTP-rate limiting afdwingen |

De oude niet-atomaire methode `enforce()` is verwijderd.

### 13.2 Advisory locks

De rate limiter gebruikt MariaDB advisory locks.

De locknaam wordt afgeleid van:

- Actieve databasenaam.
- Eventtype.
- IP-adres.

Hierdoor gebruiken requests voor hetzelfde eventtype en IP-adres binnen dezelfde database dezelfde lock.

De maximale wachttijd voor het verkrijgen van de lock bedraagt vijf seconden.

```mermaid
flowchart TD
    A[Request] --> B[Acquire advisory lock]
    B --> C[Begin transaction]
    C --> D{Rate limit reached?}
    D -- No --> E[Register attempt]
    E --> F[Commit]
    D -- Yes --> G[Rollback]
    F --> H[Release lock]
    G --> I[Release lock]
    H --> J[Continue request]
    I --> K[HTTP 429]
```

De auditregistratie wordt gecommit voordat de advisory lock wordt vrijgegeven.

Bij fouten wordt een actieve transactie teruggedraaid. De implementatie probeert de lock altijd vrij te geven via een `finally`-blok.

Database- of lockfouten leiden niet tot het toestaan van een request buiten de rate limiter.

### 13.3 Rate limits

| Endpoint | Eventtype | Maximum | Window |
|---|---|---:|---:|
| Registration | `auth.registration_attempt` | 5 | 3.600 sec |
| Login | `auth.login_attempt` | 10 | 900 sec |
| Email verification | `auth.verification_attempt` | 20 | 3.600 sec |
| Resend verification | `auth.verification_resend_attempt` | 5 | 3.600 sec |
| Forgot password | `auth.password_reset_request_attempt` | 5 | 3.600 sec |
| Reset password | `auth.password_reset_attempt` | 10 | 900 sec |
| Google login | `auth.google_start` | 10 | 900 sec |
| Google callback | `auth.google_callback_attempt` | 10 | 900 sec |
| Google link | `auth.google_link_attempt` | 5 | 900 sec |

De rate limiter gebruikt een sliding window op basis van auditrecords.

Geblokkeerde requests krijgen HTTP 429 met foutcode `RATE_LIMIT_EXCEEDED` en een `Retry-After`-header.

De header bevat momenteel de volledige ingestelde windowduur, niet de exact resterende wachttijd.

Geblokkeerde requests worden niet opnieuw als poging geregistreerd.

### 13.4 Concurrencytest

Het testscript bevindt zich in:

```text
scripts/test-rate-limiter-concurrency.php
```

Uitvoeren:

```bash
php scripts/test-rate-limiter-concurrency.php
```

Het script:

- Controleert of de LOCAL-database actief is.
- Genereert een unieke test-eventnaam.
- Start twintig onafhankelijke PHP-processen.
- Gebruikt afzonderlijke databaseverbindingen.
- Hanteert een gemeenschappelijk starttijdstip.
- Past een limiet van vijf requests binnen zestig seconden toe.
- Controleert de resultaten en database-inhoud.
- Verwijdert tijdelijke testrecords.

Verwacht resultaat:

```text
Allowed:             5
Blocked:             15
Errors:              0
Registered attempts: 5

Concurrency test: OK
Test records removed: 5
```

Op 17 december 2026 zijn drie uitvoeringen succesvol afgerond.

### 13.5 Afbakening

Deze rate limiter beschermt de PHP-authenticatie-endpoints.

De Cloudflare Worker voor 3D Tiles-distributie heeft nog geen eigen rate limiting of quota-implementatie.

## 14. Configuratie en lokale ontwikkeling

Gevoelige configuratie wordt geladen via omgevingsvariabelen.

Belangrijke configuratiegroepen:

- Applicatieomgeving.
- Databaseverbinding.
- SMTP.
- Google OAuth.
- Tiles API.

Het bestand `.env.example` bevat uitsluitend voorbeeldconfiguratie en placeholders.

Lokale PHP-server starten:

```bash
php -S 127.0.0.1:8080 scripts/dev-router.php
```

De development router beperkt toegang tot expliciet toegestane API-routes.

Deze router is niet bedoeld als productiewebserver.

### 14.1 Selectie van de applicatieomgeving

Tijdens stap 62.6 is de omgevingsselectie in
config/bootstrap.php aangescherpt.

De HTTP-hostname bepaalt niet langer welke
applicatieomgeving wordt geladen.

| Uitvoeringsomgeving | Selectiemechanisme |
|---|---|
| PHP CLI | MIGRATION_ENV |
| PHP CLI zonder MIGRATION_ENV | LOCAL |
| PHP developmentserver | LOCAL |
| Reguliere webserver | DEPLOYMENT_ENV |

Voor reguliere webservers zijn uitsluitend de waarden
test en prod toegestaan voor DEPLOYMENT_ENV.

DEPLOYMENT_ENV wordt gelezen uit de vertrouwde lokale
procesomgeving van PHP.

Een ontbrekende of ongeldige deploymentconfiguratie
leidt tot afwijzing van het request.

De PHP developmentserver kan niet worden gebruikt
om de TEST- of PROD-omgeving te selecteren.

### 14.2 Hostnamevalidatie

Na selectie van de applicatieomgeving wordt de
HTTP-hostname afzonderlijk gevalideerd.

| Omgeving | Toegestane hostnames |
|---|---|
| LOCAL | localhost, 127.0.0.1 |
| TEST | test.3dtilesnederland.nl, www.test.3dtilesnederland.nl |
| PROD | 3dtilesnederland.nl, www.3dtilesnederland.nl |

Een hostname die niet overeenkomt met de geselecteerde
omgeving leidt tot afwijzing van het request.

De hostname kan daardoor niet worden gebruikt om
een andere applicatieomgeving of databaseconfiguratie
te selecteren.

PHP CLI-processen zijn niet afhankelijk van HTTP-hostnames.

### 14.3 Bescherming van configuratiebestanden

Gevoelige configuratie wordt opgeslagen in afzonderlijke
omgevingsbestanden.

Het bestand .env.example bevat uitsluitend
voorbeeldconfiguratie en placeholders.

De Git-configuratie sluit daadwerkelijke .env-bestanden uit.

Tijdens stap 62.6 is gecontroleerd dat uitsluitend
.env.example als omgevingsbestand wordt gevolgd door Git.

Ook is de Git-historie gecontroleerd op de betreffende
.env-bestandspaden. Daarbij zijn geen daadwerkelijke
.env-bestanden aangetroffen.

Deze controle is geen volledige secretscan van alle
bestanden en de volledige Git-historie.

De LOCAL-developmentserver weigert toegang tot
niet-toegestane configuratiebestanden, Git-bestanden,
dependencies en beheerscripts.

Voor TEST en PROD moeten gevoelige configuratiebestanden
buiten de publieke documentroot worden gehouden.

### 14.4 Beperkingen van development-endpoints

De development-router bevindt zich in:

```text
scripts/dev-router.php
```

De router:

- Accepteert uitsluitend uitvoering onder PHP cli-server.
- Gebruikt een expliciete allowlist van twaalf endpoints.
- Retourneert HTTP 404 voor onbekende routes.
- Gebruikt geen dynamische bestandsselectie op basis
  van ongecontroleerde requestpaden.

ApiResponse::json(), ApiResponse::success() en
ApiResponse::error() hebben het returntype never.

De verdere scriptuitvoering wordt na het verzenden
van een JSON-response beëindigd.

De reguliere authenticatie-endpoints bevatten daarnaast
een expliciete beperking tot LOCAL en PHP cli-server.

Google-authenticatie vereist bovendien:

- GOOGLE_AUTH_ENABLED=true.
- Een geldige Google-clientconfiguratie.
- De exact geconfigureerde LOCAL-redirect URI.

Het CSRF-endpoint heeft bewust geen afzonderlijke
LOCAL-beperking. Dit endpoint genereert een CSRF-token
voor de actuele sessie en verleent geen geauthenticeerde
toegang tot gebruikersgegevens.

De authenticatiebeperkingen worden pas tijdens
gecontroleerde deployment aangepast voor TEST en PROD.

## 15. Geautomatiseerde tests

De authenticatie bevat afzonderlijke regressietests.

| Testscript | Controles |
|---|---:|
| `test-registration-service.php` | 14 |
| `test-email-verification.php` | 10 |
| `test-resend-verification.php` | 10 |
| `test-login-service.php` | 11 |
| `test-logout-service.php` | 10 |
| `test-session-timeouts.php` | 9 |
| `test-password-reset.php` | 20 |
| `test-google-authentication.php` | 40 |
| `test-user-status-service.php` | 22 |
| **Totaal** | **146** |

Volledige regressietest uitvoeren vanuit de repository-root:

```bash
php scripts/test-registration-service.php &&
php scripts/test-email-verification.php &&
php scripts/test-resend-verification.php &&
php scripts/test-login-service.php &&
php scripts/test-logout-service.php &&
php scripts/test-session-timeouts.php &&
php scripts/test-password-reset.php &&
php scripts/test-google-authentication.php &&
php scripts/test-user-status-service.php &&
php scripts/test-rate-limiter-concurrency.php
```

Deze tests zijn bedoeld voor LOCAL. Voer ze niet uit tegen productiegegevens.

### 15.1 Authenticatietoken-tests

Het aanvullende testscript bevindt zich in:

```text
scripts/test-auth-token-concurrency.php
```

Uitvoeren vanuit de repository-root:

```bash
php scripts/test-auth-token-concurrency.php
```

Het script is uitsluitend bedoeld voor LOCAL en controleert
expliciet de actieve database.

De concurrencytests gebruiken onafhankelijke PHP-processen
met afzonderlijke databaseverbindingen en een worker
readiness barrier.

| Scenario | Onderwerp | Workers | Controles |
|---|---|---:|---:|
| A | Concurrent email verification | 20 | 8 |
| B | Concurrent verification resend | 20 | 9 |
| C | Concurrent password reset | 20 | 15 |
| D | Concurrent password reset request | 20 | 14 |
| F | Password reset versus token replacement | 20 | 15 |
| H/I | Suspension token invalidation en rollback | 0 | 23 |
| **Totaal** | **7 scenario's** | **100** | **84** |

Scenario H en I gebruiken gezamenlijk één tijdelijke
testgebruiker.

Scenario F gebruikt tien workers voor wachtwoordwijziging
en tien workers voor het aanvragen van een vervangend
wachtwoordhersteltoken.

Beide mogelijke transactievolgordes worden geaccepteerd:

- Wachtwoordwijziging vindt als eerste plaats.
- Tokenvervanging vindt als eerste plaats.

In beide gevallen moet de uiteindelijke toestand van
wachtwoordhash, session version, tokens en auditregistratie
consistent zijn met de succesvolle acties.

Het script controleert de resultaten en verwijdert de
tijdelijke gebruikers, accounts en bijbehorende testrecords.

### 15.2 Databaseverbindingslimieten

Op 17 december 2026 is voor de LOCAL-databasegebruiker
de volgende Hostinger-resourcelimiet vastgesteld:

| Eigenschap | Waarde |
|---|---:|
| Resource | max_connections_per_hour |
| Maximum | 500 |
| MariaDB-foutcode | 1226 |

Een volledige uitvoering van de authenticatietoken-tests
gebruikt normaal gesproken 101 databaseverbindingen:
één hoofdproces en honderd workerprocessen.

Herhaalde uitvoeringen binnen hetzelfde uur kunnen daardoor
de databaseverbindingslimiet bereiken.

Bij het bereiken van deze limiet worden nieuwe
databaseverbindingen geweigerd.

Na het beschikbaar komen van nieuwe databaseverbindingen
kan de test opnieuw worden uitgevoerd.

Er zijn hiervoor geen wijzigingen aangebracht aan PDO,
de authenticatieservices of de hostingconfiguratie.

De databaseverbindingslimieten voor TEST en PROD moeten
afzonderlijk worden gecontroleerd.

### 15.3 Google-authenticatietests

Tijdens stap 62.5 is het bestaande Google-authenticatietestscript
uitgebreid van 28 naar 40 controles.

Het testscript bevindt zich in:

```text
scripts/test-google-authentication.php
```

Het script ondersteunt twee uitvoeringsmodi.

Offline OAuth-tests:

```bash
php scripts/test-google-authentication.php --offline
```

Volledige Google-authenticatietest:

```bash
php scripts/test-google-authentication.php
```

| Onderdeel | Controles |
|---|---:|
| PKCE en state-validatie | 10 |
| Algemene claimvalidatie | 7 |
| Betrouwbaarheid e-mailadressen | 5 |
| Accountprovisioning en Google-login | 4 |
| Accountkoppeling en lokale authenticatie | 14 |
| **Totaal** | **40** |

De offline uitvoering bevat 22 controles en vereist geen
databaseverbinding of daadwerkelijke communicatie met Google.

De volledige uitvoering bevat daarnaast 18 databasegerelateerde
controles.

De databasegerelateerde tests gebruiken tijdelijke fixtures
binnen een databasetransactie die na afloop wordt teruggedraaid.

De oorspronkelijke 28 controles zijn behouden.

De aanvullende controles valideren het behoud van geldige
OAuth-transacties, de verwijdering van verlopen transacties
en de betrouwbaarheid van Google-e-mailadressen.

## 16. HTTP-integratietests

De rate-limitblokkades zijn voor alle negen beveiligde authenticatie-endpoints gecontroleerd.

| Endpoint | Resultaat |
|---|---|
| Registration | Geslaagd |
| Login | Geslaagd |
| Email verification | Geslaagd |
| Resend verification | Geslaagd |
| Forgot password | Geslaagd |
| Reset password | Geslaagd |
| Google login | Geslaagd |
| Google callback | Geslaagd met vooraf aangemaakte auditrecords |
| Google link | Geslaagd |

Bij Google link is aanvullend gecontroleerd:

- Vijf onjuiste wachtwoorden leiden tot HTTP 401.
- De volgende twee requests leiden tot HTTP 429.
- Exact vijf auditrecords worden geregistreerd.
- De correcte gebruikers-ID wordt geregistreerd.
- De bestaande authenticatiesessie blijft geldig.
- Er wordt geen Google-identiteit toegevoegd.
- De testsessie kan correct worden beëindigd.

De Google callback-test valideert de rate-limitblokkade met een geldige tijdelijke OAuth-state en vooraf aangemaakte auditrecords. Er zijn daarbij geen tien daadwerkelijke Google-authenticaties uitgevoerd.

## 17. Acceptatieresultaten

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
| User status service | 22/22 geslaagd (onderdeel van regressietests) |
| HTTP sessie-invalidatie | 9/9 geslaagd |
| Auditregistratie statuswijzigingen | Geslaagd |
| Cleanup tijdelijke HTTP-testgegevens | Geslaagd |
| Rate-limit concurrencytests | 3/3 geslaagd |
| HTTP rate-limitblokkades | 9/9 geslaagd |
| Authenticatietoken-tests | 7/7 scenario's geslaagd |
| Authenticatietoken-controles | 84/84 geslaagd |
| Authenticatietoken workerprocessen | 100 |
| Authenticatietoken workerfouten | 0 |
| Tokeninvalidatie bij suspensie | Geslaagd |
| Transactionele rollback | Geslaagd |
| Cleanup tijdelijke token-testgegevens | 70 records verwijderd |
| PHP-syntaxcontrole | Geslaagd |
| Git diff whitespacecontrole | Geslaagd voor gevolgde bestanden |
| Oude niet-atomaire rate limiter | Verwijderd |

Alle resultaten hebben betrekking op LOCAL.

### 17.1 HTTP-integratietest sessie-invalidatie

De permanente sessie-invalidatie is gecontroleerd met een tijdelijke, geverifieerde gebruiker en drie onafhankelijke authenticatiesessies.

| Test | Verwacht | Resultaat |
|---|---|---|
| Login sessie A | HTTP 200 | Geslaagd |
| Login sessie B | HTTP 200 | Geslaagd |
| Sessie A vóór suspensie | HTTP 200 | Geslaagd |
| Sessie B vóór suspensie | HTTP 200 | Geslaagd |
| Sessie A tijdens suspensie | HTTP 401 | Geslaagd |
| Sessie A na heractivering | HTTP 401 | Geslaagd |
| Sessie B na heractivering | HTTP 401 | Geslaagd |
| Nieuwe login sessie C | HTTP 200 | Geslaagd |
| Validatie nieuwe sessie C | HTTP 200 | Geslaagd |
| Omgevingsselectie via PHP CLI | 5/5 geslaagd |
| HTTP-hostnamevalidatie | 5/5 geslaagd |
| Bescherming configuratiebestanden via developmentserver | 8/8 geslaagd |
| Afzonderlijke LOCAL-sessieopslag | Geslaagd |
| Sessiedirectoryrechten | 700 |
| Sessiebestandsrechten | 600 |
| Sessiehergebruik | Geslaagd |
| CSRF-tokenbehoud | Geslaagd |
| Afwijzing ongeldige sessieopslag | Geslaagd |
| Development-router toegangsbeperkingen | 2/2 geslaagd |
| Beoordeling authenticatie-endpoints | 12/12 beoordeeld |

Sessie B is tijdens de suspensie bewust niet geraadpleegd.

De session version is tijdens de suspensie verhoogd van 1 naar 2 en is tijdens heractivering ongewijzigd gebleven.

Hiermee is aangetoond dat bestaande authenticatiesessies na heractivering niet opnieuw geldig worden.

De auditregistratie bevatte exact één `user.suspended`-event en één `user.reactivated`-event, beide met de correcte gebruikers-UUID en metadata.

Aanvullend zijn het uitloggen van sessie C, afwijzing van het oude CSRF-token en afwijzing van de beëindigde sessie succesvol gecontroleerd.

De tijdelijke gebruiker, het persoonlijke account en alle bijbehorende testrecords zijn na afloop gecontroleerd verwijderd. Algemene rate-limitingrecords zonder gebruikers-ID zijn behouden.

### 17.2 Authenticatietoken-tests

Op 17 december 2026 is de volledige testset succesvol
uitgevoerd in LOCAL.

| Scenario | Succesvolle acties | Afgewezen acties | Workerfouten | Resultaat |
|---|---:|---:|---:|---|
| A | 1 | 19 | 0 | Geslaagd |
| B | 1 | 19 | 0 | Geslaagd |
| C | 1 | 19 | 0 | Geslaagd |
| D | 1 | 19 | 0 | Geslaagd |
| F | 1 | 19 | 0 | Geslaagd |
| **Totaal** | **5** | **95** | **0** | **Geslaagd** |

Bij scenario F is de aanvraag voor een vervangend
wachtwoordhersteltoken als eerste succesvol verwerkt.

Alle wachtwoordwijzigingen met het oorspronkelijke token
zijn terecht afgewezen. De oorspronkelijke wachtwoordhash
en session version zijn ongewijzigd gebleven.

De omgekeerde transactievolgorde wordt ondersteund door
de test, maar is tijdens deze uitvoering niet waargenomen.

Scenario H heeft bevestigd dat openstaande resettokens bij
suspensie ongeldig worden en na heractivering ongeldig
blijven.

Scenario I heeft bevestigd dat een rollback de oorspronkelijke
gebruikersstatus, session version, tokenvaliditeit,
tokenvervaldatum en auditregistratie herstelt.

| Scenario | Verwijderde testrecords |
|---|---:|
| A | 9 |
| B | 10 |
| C | 12 |
| D | 13 |
| F | 13 |
| H/I | 13 |
| **Totaal** | **70** |

Na de authenticatietoken-tests zijn alle negen functionele
authenticatieregressietests opnieuw succesvol uitgevoerd.

Alle 134 functionele controles zijn geslaagd.

De eerdere onderbreking door de Hostinger-limiet voor
databaseverbindingen is niet aangemerkt als een functionele
fout in de authenticatie-implementatie.

Stap 62.4 is functioneel geaccepteerd voor LOCAL.

### 17.3 Google OAuth-beveiliging

Op 17 december 2026 zijn de aanvullende Google OAuth-tests
succesvol uitgevoerd in LOCAL.

| Onderdeel | Resultaat |
|---|---|
| PHP-syntaxcontrole | Geslaagd |
| Offline OAuth-tests | 22/22 geslaagd |
| Volledige Google-authenticatietest | 40/40 geslaagd |
| Behoud OAuth-transactie bij onjuiste state | Geslaagd |
| Behoud OAuth-transactie bij ontbrekende state | Geslaagd |
| Eenmalige consumptie van geldige state | Geslaagd |
| Verwijdering verlopen OAuth-transactie | Geslaagd |
| Acceptatie geverifieerd Gmail-adres | Geslaagd |
| Acceptatie geverifieerd Workspace-adres | Geslaagd |
| Afwijzing extern e-mailadres zonder hd | Geslaagd |
| Afwijzing extern e-mailadres met lege hd | Geslaagd |
| Afwijzing ongeverifieerd Workspace-adres | Geslaagd |
| Daadwerkelijke Google-login | Geslaagd |
| Behoud bestaande gebruikersidentiteit | Geslaagd |

De daadwerkelijke Google-login is uitgevoerd met een
bestaande Google-gebruiker in LOCAL.

Na succesvolle authenticatie is de gebruiker doorgestuurd
naar me.php. De JSON-response bevatte de oorspronkelijke
gebruikers-ID en gebruikers-UUID.

De bestaande accountprovisioning, expliciete accountkoppeling
en lokale authenticatie zijn succesvol gevalideerd via
de geautomatiseerde servicetests.

Een daadwerkelijke Google Workspace-login en een volledige
interactieve accountkoppeling zijn niet uitgevoerd.

Er zijn geen aanvullende Google-concurrencytests uitgevoerd.

De wijzigingen vereisen geen databasemigratie.

Het totale aantal beschikbare functionele
authenticatieregressiecontroles is verhoogd van 134 naar 146.

De geïntegreerde uitvoering van de 146 functionele controles is tijdens stap 62.7 succesvol afgerond.

Stap 62.5 is functioneel geaccepteerd voor LOCAL.

### 17.4 Omgevingsconfiguratie en isolatie

Op 17 december 2026 zijn de omgevingsconfiguratie
en sessie-isolatie succesvol gevalideerd in LOCAL.

#### Omgevingsselectie

| Controle | Resultaat |
|---|---|
| PHP CLI zonder MIGRATION_ENV | LOCAL |
| PHP CLI met MIGRATION_ENV=local | LOCAL |
| PHP CLI met ongeldige omgeving | Afgewezen |
| PHP CLI met afwijkende HTTP-hostname | LOCAL |
| PHP CLI met conflicterende DEPLOYMENT_ENV | LOCAL |

#### HTTP-hostnamevalidatie

| Hostname | Resultaat |
|---|---|
| 127.0.0.1 | HTTP 200 |
| localhost | HTTP 200 |
| test.3dtilesnederland.nl | Afgewezen |
| 3dtilesnederland.nl | Afgewezen |
| Onbekende hostname | Afgewezen |

#### Bescherming configuratiebestanden

De volgende routes zijn gecontroleerd via de
LOCAL-developmentserver:

| Route | Resultaat |
|---|---|
| /.env | HTTP 404 |
| /.env.example | HTTP 404 |
| /.git/config | HTTP 404 |
| /config/bootstrap.php | HTTP 404 |
| /config/database.php | HTTP 404 |
| /composer.json | HTTP 404 |
| /vendor/autoload.php | HTTP 404 |
| /scripts/migrate.php | HTTP 404 |

#### Server-side sessieopslag

| Controle | Resultaat |
|---|---|
| Nieuwe sessie aanmaken | Geslaagd |
| Fysieke opslag in private directory | Geslaagd |
| Overeenkomst cookie en sessiebestand | Geslaagd |
| Directoryrechten 700 | Geslaagd |
| Bestandsrechten 600 | Geslaagd |
| Sessiehergebruik | Geslaagd |
| Behoud CSRF-token | Geslaagd |
| HttpOnly-cookie | Geslaagd |
| SameSite=Lax | Geslaagd |
| Afwijzing ongeldige sessiedirectory | Geslaagd |

De negatieve test heeft bevestigd dat bij een
niet-bestaande sessiedirectory geen actieve
PHP-sessie wordt gestart.

#### Development-router

| Controle | Resultaat |
|---|---|
| Uitvoering onder normale PHP CLI | Afgewezen |
| Onbekend endpoint | HTTP 404 |
| Correcte JSON-foutresponses | Geslaagd |
| Beoordeling twaalf authenticatie-endpoints | Afgerond |

De implementatiewijzigingen zijn beperkt tot:

- config/bootstrap.php.
- config/session.php.
- .env.example.

De bestaande databasearchitectuur, authenticatieservices
en development-router zijn ongewijzigd gebleven.

Er zijn geen aanvullende dependencies geïntroduceerd
en er is geen databasemigratie vereist.

De PHP-syntaxcontrole en Git diff whitespacecontrole
zijn succesvol uitgevoerd.

De daadwerkelijke werking van DEPLOYMENT_ENV,
database-isolatie, sessie-isolatie en toegangsbeperkingen
op Hostinger TEST en PROD moet nog worden gevalideerd.

Stap 62.6 is functioneel geaccepteerd voor LOCAL.

### 17.5 Geïntegreerde regressietests — stap 62.7

Op 17 december 2026 zijn de geplande regressie- en beveiligingstests in LOCAL afgerond.

| Onderdeel | Resultaat |
|---|---|
| Technische basistests | SQL-parser 16/16, accountservice 10/10, database/TLS en mailtemplates geslaagd |
| Functionele authenticatietests | 146/146 geslaagd over meerdere uitvoeringen |
| Rate limiter concurrency | 20 workers: 5 toegestaan, 15 geblokkeerd, 0 fouten; 5 testrecords verwijderd |
| Authenticatietoken concurrency | 7 scenario's, 84/84 controles, 100 workers, 5 succesvolle acties, 95 afgewezen, 0 fouten; 70 testrecords verwijderd |

De logout- en sessietime-outtests zijn aangepast om hun tijdelijke sessiedirectory via SESSION_SAVE_PATH te configureren in plaats van rechtstreeks via session_save_path(). De sessiehandler is files. Na correctie zijn respectievelijk 10/10 en 9/9 controles geslaagd. De sessietime-outtest gebruikt een bestaande actieve LOCAL-testgebruiker. Er zijn geen applicatiebestanden gewijzigd.

#### HTTP-integratie

| Onderdeel | Resultaat |
|---|---|
| Beschikbaarheid PHP-server | HTTP 200 voor CSRF-endpoint |
| Omgevingsisolatie en hostnamevalidatie | 5/5 geslaagd |
| Sessieopslag en cookies | Private opslag, rechten 700/600, HttpOnly en SameSite=Lax gevalideerd |
| CSRF | Ontbrekend, ongeldig en sessievreemd token: 403 |
| Login, sessievalidatie en logout | 6/6 onderdelen geslaagd; sessie-ID vernieuwd, oud bestand verwijderd, hergebruik na logout 401/403 |
| HTTP-rate-limiting | Forgot password: vijf keer 202, zesde verzoek 429, RATE_LIMIT_EXCEEDED, Retry-After 3600 |
| Google OAuth | Ongeldige callback 403; echte Gmail-login met bestaande gebruiker en callback 303 |
| Bescherming interne bestanden | 14/14 routes HTTP 404 |
| Eindbeoordeling | Geplande LOCAL-controles geslaagd |

Bij de succesvolle Google-callback zijn Cache-Control: no-store, no-cache, must-revalidate en Referrer-Policy: no-referrer vastgesteld. De redirect verwijst naar /api/account/me.php. De sessie-ID wordt vernieuwd en de cookie bevat HttpOnly en SameSite=Lax. Secure ontbreekt zoals verwacht bij LOCAL HTTP. De negatieve callback retourneert Cache-Control: no-store en Referrer-Policy: no-referrer.

De HTTP-rate-limitregressie is uitgevoerd op één representatief endpoint; de eerdere controles van alle negen endpoints blijven afzonderlijke historische resultaten. De vijf reguliere auditrecords van deze HTTP-test zijn behouden. De tijdelijke cookie jar en shellvariabelen zijn verwijderd. De private sessiedirectory is niet leeggemaakt.

De eerdere beperkingen van de concurrencytests blijven gelden. Een echte Workspace-login, interactieve accountkoppeling, aanvullende Google-concurrencytests en deploymentvalidatie zijn niet uitgevoerd. De definitieve LOCAL-acceptatie is vastgelegd in paragraaf 17.6.

### 17.6 Definitieve acceptatie — stap 62.8

Op 17 december 2026 is fase 3 formeel geaccepteerd voor LOCAL op basis van de eerder uitgevoerde functionele regressietests, concurrencytests en HTTP-integratie- en beveiligingscontroles.

| Onderdeel | Besluit |
|---|---|
| Omgeving | LOCAL |
| Referentiecommit geteste implementatie | `8df5604` |
| Functionele acceptatie | Geslaagd |
| Beveiligingsacceptatie | Geslaagd binnen de geteste scenario's |
| Blokkerende aandachtspunten voor fase 4 | Geen vastgesteld |
| Productieacceptatie | Open |

De authenticatielaag is geaccepteerd als fundament voor API-keymanagement, abonnementenbeheer en het toekomstige klantportaal. De acceptatie is geen onafhankelijke penetratietest of productiecertificering. Tijdens stap 62.8 zijn geen aanvullende applicatiewijzigingen, databasemigraties of nieuwe tests uitgevoerd.

#### Verplichte validatie vóór productiegebruik

Tijdens gecontroleerde deployment (fase 9) worden eerst TEST en vervolgens PROD gevalideerd:

- Vertrouwde server-side DEPLOYMENT_ENV-configuratie, hostnamevalidatie en afzonderlijke databases, gebruikers, rechten en verbindingslimieten.
- HTTPS, Secure-, HttpOnly- en SameSite-cookies, afzonderlijke private sessiedirectories, toegangsrechten en automatische opruiming.
- Bescherming van configuratiebestanden, dependencies en beheerscripts via de daadwerkelijke webserver; beoordeling van de PHP X-Powered-By-header.
- Afzonderlijke Google OAuth-configuraties en redirect-URI's, callbackheaders en bescherming van gevoelige gegevens in serverlogs.
- Daadwerkelijke SMTP-verzending vanuit TEST en PROD.
- Vertrouwde proxyconfiguratie en IP-adresdetectie.
- Gecontroleerde activering van authenticatie-endpoints en regressievalidatie met veilige testgegevens.
- Daadwerkelijke Google Workspace-login en aanvullende tests van gelijktijdige Google-registraties en accountkoppelingen vóór productie.

#### Bewust uitgestelde werkzaamheden

| Onderdeel | Vervolg |
|---|---|
| Interactieve Google-accountkoppeling | Fase 7, klantportaal; valideren vóór publieke beschikbaarstelling van deze functie |
| Aanvullende token-concurrencyscenario's en niet-waargenomen transactievolgorde | Uitgesteld; beperkingen in paragraaf 19 behouden |
| Afhankelijkheid bestaande LOCAL-testgebruiker bij sessietime-outtest | Uitgesteld |
| Auditretentie en beveiligingsmonitoring | Fase 6; operationeel inrichten vóór productie |
| Cloudflare Worker rate limiting | Fase 4/6 |
| Datasetquota | Fase 5/6 |
| Accountbeheer en gebruikerssuspensie via beheerinterface | Fase 7 |

Alle overige bekende beperkingen in paragraaf 19 blijven van kracht. De uitgestelde werkzaamheden blokkeren de start van fase 4 niet. Hun relevantie voor productiegebruik wordt tijdens de productieacceptatie opnieuw beoordeeld.

## 18. Geïntegreerde beveiligingscontrole — stap 62

| Stap | Onderwerp | Status |
|---|---|---|
| 62.1 | Geïntegreerd beveiligingsplan | Afgerond |
| 62.2 | Atomaire rate limiting | Afgerond in LOCAL |
| 62.3 | Permanente sessie-invalidatie bij gebruikerssuspensie | Afgerond in LOCAL |
| 62.4 | Token concurrency en transacties | Afgerond in LOCAL |
| 62.5 | Google OAuth-beveiliging | Afgerond in LOCAL |
| 62.6 | Omgevingsconfiguratie en isolatie | Afgerond in LOCAL |
| 62.7 | Geïntegreerde regressie- en beveiligingstests | Afgerond in LOCAL |
| 62.8 | Definitieve acceptatie en documentatie | Afgerond in LOCAL |

## 19. Bekende beperkingen en aandachtspunten

### Sessiebeheer

- Permanente sessie-invalidatie bij gebruikerssuspensie is geïmplementeerd en gevalideerd in LOCAL.
- Heractivering maakt eerder uitgegeven authenticatiesessies niet opnieuw geldig.
- Statuswijzigingen moeten via `UserStatusService` verlopen. Rechtstreekse SQL-statuswijzigingen kunnen het invalidatiemechanisme omzeilen.
- Het toekomstige beheerportaal moet gebruikmaken van deze service en voorzien in autorisatie en registratie van de uitvoerende beheerder.
- Sessie-invalidatie vindt plaats bij de eerstvolgende server-side sessievalidatie. Reeds lopende requests worden niet automatisch afgebroken.
- Gelijktijdige statuswijzigingen en eventuele fouten tijdens auditregistratie zijn nog niet afzonderlijk getest.
- Permanente invalidatie van eerder uitgegeven wachtwoordhersteltokens bij suspensie en heractivering is geïmplementeerd en gevalideerd in LOCAL.
- Gebruikerssuspensie staat los van suspensie van een commercieel account en de bijbehorende API-keyrechten.
- Afzonderlijke server-side sessieopslag is geïmplementeerd
  en gevalideerd in LOCAL.
- De daadwerkelijke sessie-isolatie tussen TEST en PROD
  moet tijdens deployment worden gevalideerd.
- Afzonderlijke sessiedirectories vormen geen volledige
  beveiligingsgrens wanneer omgevingen onder dezelfde
  systeemgebruiker draaien.
- De automatische opruiming van sessiebestanden moet
  voor TEST en PROD worden gecontroleerd.

### Rate limiting

- De huidige limieten zijn gebaseerd op eventtype en IP-adres.
- Aanvullende accountgebonden bescherming tegen gedistribueerde aanvallen moet worden beoordeeld.
- IPv6-adresnormalisatie moet worden beoordeeld.
- Vertrouwde proxyconfiguratie en IP-adresdetectie moeten voor deployment worden gevalideerd.
- Exceptions tijdens het vrijgeven van advisory locks kunnen de oorspronkelijke exception overschrijven.
- De concurrencytest gebruikt een gezamenlijk starttijdstip, maar geen strikte worker readiness barrier.
- De concurrencytest heeft geen expliciete maximale uitvoeringstijd per worker.

### Google OAuth

- Ongeldige OAuth-states worden afgewezen voordat de rate
  limiter wordt aangeroepen.
- Een onjuiste of ontbrekende state vernietigt niet langer
  een nog geldige OAuth-transactie.
- Geldige OAuth-transacties kunnen slechts eenmaal worden
  geconsumeerd.
- Verlopen OAuth-transacties worden bij validatie verwijderd.
- Google-authenticatie is bewust beperkt tot geverifieerde
  Gmail- en Google Workspace-adressen.
- Externe Google-e-mailadressen zonder geldige hd-claim
  worden niet ondersteund.
- Reguliere registratie met externe e-mailadressen blijft
  mogelijk via de eigen e-mailverificatieprocedure.
- Expliciete accountkoppeling is succesvol getest op
  serviceniveau, maar nog niet volledig interactief.
- Een daadwerkelijke Google Workspace-login moet nog
  worden gevalideerd.
- Gelijktijdige Google-registraties en accountkoppelingen
  zijn niet afzonderlijk getest.
- OAuth-gegevens mogen niet terechtkomen in serverlogs
  of URL-logging.
- De uiteindelijke callback-responseheaders moeten tijdens
  deployment worden gecontroleerd.
- Google OAuth-configuratie voor TEST en PROD moet nog
  operationeel worden gevalideerd.

### Tokens en transacties

- De belangrijkste gelijktijdige verificatie- en
  wachtwoordherstelverzoeken zijn succesvol getest in LOCAL.
- Locking, tokenconsumptie en gebruikersstatuswijzigingen
  zijn gezamenlijk beoordeeld.
- Bij scenario F is de transactievolgorde waarbij
  tokenvervanging als eerste plaatsvindt succesvol getest.
  De omgekeerde volgorde is niet afzonderlijk waargenomen.
- Gelijktijdige e-mailverificatie versus tokenvervanging
  en gelijktijdig wachtwoordherstel versus gebruikerssuspensie
  zijn niet als afzonderlijke gemengde concurrencytests
  uitgevoerd.
- Geforceerde fouten tijdens auditregistratie zijn niet
  afzonderlijk getest.
- De normale transactionele rollback is succesvol gevalideerd.
- De LOCAL-databasegebruiker heeft een limiet van 500 nieuwe
  databaseverbindingen per uur.
- De databaseverbindingslimieten en transactionele werking
  moeten voor TEST en PROD worden gevalideerd.

### Deployment

- TEST en PROD zijn nog niet volledig ingericht en gevalideerd.
- HTTPS- en cookieconfiguratie moeten worden gecontroleerd.
- Omgevingsselectie is niet langer afhankelijk van de
  HTTP-hostname.
- DEPLOYMENT_ENV moet via vertrouwde server-side configuratie
  op Hostinger worden ingesteld en gevalideerd.
- Hostnamevalidatie moet voor TEST en PROD functioneel
  worden gecontroleerd.
- Afzonderlijke databasegebruikers en bijbehorende
  databaserechten moeten worden gevalideerd.
- Gevoelige configuratiebestanden moeten buiten de
  publieke documentroot worden gehouden.
- Afzonderlijke private sessiedirectories moeten worden
  aangemaakt en voorzien van passende toegangsrechten.
- De automatische opruiming van sessiebestanden moet
  worden gecontroleerd.
- Directe toegang tot configuratiebestanden, dependencies
  en beheerscripts moet via de productiewebserver worden
  uitgesloten.
- De development-router mag niet worden gebruikt als
  productiewebserver.
- De tijdelijke LOCAL-beperkingen van authenticatie-endpoints
  mogen pas tijdens gecontroleerde deployment worden aangepast.
- De PHP X-Powered-By-header moet voor deployment
  worden beoordeeld.
- Auditretentie en operationele monitoring moeten worden ingericht.

## 20. Vervolg

De geïntegreerde beveiligingscontrole is afgerond voor LOCAL. De authenticatielaag vormt de geaccepteerde basis voor fase 4: API-keybeheer en Cloudflare-synchronisatie. Fase 4 kan worden gestart.

Daarna volgen abonnementen, Stripe-integratie, gebruiksstatistieken, het klantportaal, datasetpublicatie en productie-deployment.

De authenticatielaag wordt pas als productiegereed beschouwd nadat de resterende beveiligingscontroles en deploymentvalidaties succesvol zijn afgerond.
