# 3DTilesNederland — frontend 0.1.0 (LOCAL preview)

Statische frontend met de bestaande LOCAL authenticatie-API. Registreren,
inloggen, uitloggen, verificatie aanvragen, wachtwoordherstel en Google-login
(als Google in de lokale .env is geconfigureerd) gebruiken de echte backend.
De bestaande verify/reset-pagina's blijven voorlopig ongewijzigd.
LOCAL abonnementsstatus, Stripe TEST Checkout en klantenportaal zijn aangesloten. API-keybeheer volgt.
Alle pagina's staan op noindex,nofollow; niet voor TEST of PROD.

## Lokaal starten

Node.js 20.11+ (22 of nieuwer aanbevolen) en PHP met de bestaande backendvereisten.
Stop eerst een eerder draaiende PHP-devserver op poort 8080 met Ctrl+C.

    cd ~/Repos/3dtilesnederland2026/frontend
    npm install
    npm test
    npm run dev

Open http://127.0.0.1:8080/ (niet localhost of poort 8091).
De nieuwe dev-router serveert alleen dist en geeft /api/ door aan de bestaande
PHP-dev-router. De backend laadt uitsluitend de bestaande LOCAL .env en houdt
de bestaande LOCAL-only controles. PHP sessiecookies zijn HTTP-only.
De vaste poort sluit aan op de bestaande e-mail- en Google-callbacklinks.
De lokale sessie-directory moet bestaan en schrijfbaar zijn; gebruik de lokale
database en veilige mailconfiguratie. Gebruik alleen eigen test-e-mailadressen.
Geen configuratie of secrets in de browser. Google blijft optioneel.

Herbouw met npm run build na tekstwijzigingen; vernieuw de browser. Stop met Ctrl+C.
Voor uitsluitend statische preview: npm run dev:preview (poort 8091, geen account).
Geen upload naar een webserver vanuit deze stap.

## Lokale acceptatie account

- Open /account/; niet-ingelogd zie je login en registratie.
- Registreer een nieuw eigen testaccount, ontvang verificatiemail, volg de link
  en bevestig op de bestaande PHP-verificatiepagina. Ga terug naar /account/.
- Log in, controleer naam en e-mailadres, vernieuw de pagina.
- Log uit en vernieuw opnieuw; je hoort niet meer ingelogd te zijn.
- Test onjuist wachtwoord, wachtwoord vergeten, verificatiemail opnieuw sturen.
- Volg een herstellink en keer daarna terug naar /account/.
- Indien Google geconfigureerd: test inloggen en terugkeren naar /account/.
  Bij niet-geconfigureerde Google-authenticatie kan een bestaande API-foutpagina verschijnen.

Er wordt geen echte betaling gedaan. Aanmelding en e-mailverzending zijn echte
lokale backendacties, dus test met de eigen testmailbox en gecontroleerde instellingen.

## Zelf instructies onderhouden

De bestanden onder content/kennisbank zijn de enige bron voor de inhoud.
Voeg een bestand toe met een kleine frontmatter (key: tekst, zonder quotes)
en daarna Markdown, bijvoorbeeld:

    ---
    title: Een eigen tileset publiceren
    description: Een korte uitleg van het onderwerp.
    category: Visualiseren en publiceren
    order: 50
    featured: false
    ---
    ## Voorbereiden

    Schrijf hier de instructie.

Beschikbare categorieën: Basiskennis, Zelf tilesets genereren,
Data voorbereiden, Visualiseren en publiceren.

De bestandsnaam bepaalt de URL, bijvoorbeeld publiceren.md wordt
/kennisbank/publiceren/. Gebruik lowercase letters, cijfers en koppeltekens.
Behouden van bestandsnamen voorkomt brekende links. Tekst, lijsten,
Markdown-koppen, tabellen, links en codeblokken worden statisch gerenderd.
De inhoudsopgave, zoeklijst, categorie en gerelateerde instructies worden
automatisch opgebouwd. Codeblokken krijgen een kopieerknop.
Koptekst in frontmatter is de H1; gebruik ## voor secties en ### voor subsecties.

Afbeeldingen in Markdown: sla eigen screenshots op onder assets en
verwijs bijvoorbeeld met ![Beschrijving](/assets/eigen-voorbeeld.webp).
Alleen vertrouwde repo-inhoud, geen door bezoekers ingediende Markdown.
Ruwe HTML wordt geescaped. Vertrouwde HTTPS-bronnen kunnen worden gelinkt.

Datasetpagina's volgen hetzelfde formaat in content/datasets. Extra metadata:
code (exacte bestaande cataloguscode), order en description. Bronversies,
actualiteit, licentie, beschikbaarheid en detaillering zijn nog niet
inhoudelijk gecertificeerd en moeten worden aangevuld voor publicatie.

## Wat nog volgt

- De oorspronkelijke instructies zijn in deze versie beknopte nieuwe
  introducties op basis van de bestaande onderwerpen, geen complete
  overname van de WordPress-inhoud. Controleer rechten, auteurschap,
  bronnen, codevoorbeelden en softwareversies vóór de migratie.
- Oude URL's inventariseren en redirects/SEO uitwerken vóór go-live.
- Vervang assets/hero.webp door eigen 3DCityTour screenshot vóór publicatie.
  Huidige afbeelding is een gegenereerde fictieve 3D-wijk (illustratief).
  De huidige 3DCityTour links wijzen naar de homepage; concrete Digital Twin
  of dataset-deeplinks volgen na het bepalen van de juiste IDs.
- API-keybeheer wordt in de volgende stap gekoppeld. Zie docs/05-billing-account-dashboard.md voor LOCAL billing-acceptatie.
- Juridische pagina's, definitieve btw-weergave en toegankelijkheid/SEO
  controleren vóór productie.
- Later de frontend-build koppelen aan de juiste webroot en PHP API.
  De Google-callback verwijst lokaal naar /account/; geen .env-wijzigingen.

## Build en tests

npm run build genereert alleen frontend/dist; node_modules en dist zijn
genegeerd door Git. npm test controleert aantal pagina's, interne links,
ankers, assets, unieke heading-ID's, codeblokken en preview noindex.
De accountclient-tests gebruiken gecontroleerde mock-antwoorden, geen echte accounts.
Bij eerste npm install ontstaat package-lock.json; commit die later mee.
