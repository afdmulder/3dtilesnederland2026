# 13 - Technische TEST-acceptatie

## Algemene gegevens

- Datum: 27 december 2026
- Omgeving: TEST
- Branch: feature/billing-integration
- Geteste implementatie: 1dd634d
- Website: https://test.3dtilesnederland.nl
- Tiles API: https://api-test.3dtiles.nl
- Billing: Stripe Sandbox
- Status: technische acceptatiereeks afgerond
  met gedocumenteerde testbeperkingen

## 1. Infrastructuur

- Afzonderlijke LOCAL- en TEST-databases.
- Afzonderlijke Cloudflare KV-namespaces.
- Afzonderlijke Cloudflare API-tokens.
- Afzonderlijke tiles API-domeinen.
- Afzonderlijke TEST-storagebucket.
- Beveiligde TEST-accountomgeving.
- API-key-synchronisatie via dedicated TEST-cron.

Resultaat: PASS.

## 2. Abonnementen en Billing Service

Geslaagde functionele controles:

- DATA-abonnement afsluiten.
- Eerste Stripe-testbetaling.
- Automatische maandelijkse vervolgbetaling.
- Verwerking van gewijzigde abonnementsperioden.
- Verwerking van mislukte vervolgbetaling.
- Overgang naar past_due.
- Betalingsherstel via het Stripe-klantportaal.
- Overgang terug naar active.
- Onmiddellijke abonnementsbeëindiging.
- Inplannen van opzegging aan het periode-einde.
- Beëindiging bij het bereiken van de gesimuleerde einddatum.
- Automatische terugkeer naar FREE.
- Automatische verwerking van billing-notificaties.

De maandprijs tijdens deze test bedroeg EUR 7,95.

Resultaat: PASS voor de gecontroleerde
statusovergangen en notificatieverwerking.

## 3. API-key-management

Geslaagde controles:

- API-key aanmaken.
- API-key deactiveren.
- API-key heractiveren.
- API-key definitief intrekken.
- Vervaldatum instellen en verwijderen.
- Toegestane origins beheren.
- Datasetrechten toevoegen en verwijderen.
- Synchronisatie met Cloudflare KV.
- Behoud van API-keys bij verlies van abonnementsrechten.
- Ingetrokken API-keys blijven ingetrokken
  bij herstel of vernieuwing van een abonnement.

Resultaat: PASS.

## 4. Tiles API en datasetrechten

Geteste datasets:

- buildings_nl
- trees_nl
- forests_nl
- streetlights_nl

Voor alle vier datasets zijn de volgende
bestandstypen succesvol opgevraagd:

- tileset.json
- subtrees/0_0_0.subtree
- content/1_0_0.glb

HTTP-resultaten:

| Test | Resultaat |
|---|---|
| Geldige key en toegewezen dataset | 200 |
| Verkeerde origin | 403 |
| Ontbrekende origin | 403 |
| Niet-toegewezen dataset | 403 |
| TEST-key op LOCAL API | 401 |
| Gedeactiveerde key | 401 |
| Geheractiveerde key | 200 |
| Definitief ingetrokken key | 401 |
| Verlopen API-key | 403 |
| Beeindigd abonnement | 401 |

De gebouwen-voorbeeldtileset is daadwerkelijk
ingeladen in de 3DCityTour-viewer.

Resultaat: PASS voor geteste distributie-
en autorisatiescenario's.

## 5. Eindcontrole

Na de gesimuleerde abonnementsbeeindiging:

- Abonnement: FREE.
- Abonnementsstatus: cancelled.
- API-toegangsrecht: uitgeschakeld.
- Oorspronkelijke API-key: revoked.
- Tweede API-key: active.
- Beide synchronisatieversies: 14/14.

API-key-synchronisatiewachtrij:

- Completed: 25.
- Superseded: 3.
- Pending: 0.
- Failed: 0.

Billing-inbox:

- Processed: 21 tijdens de eindcontrole.

Laatste API-test:

| Dataset | HTTP-status |
|---|---|
| buildings_nl | 401 |
| trees_nl | 401 |
| forests_nl | 401 |
| streetlights_nl | 401 |

Resultaat: geen effectieve datatoegang
na abonnementsbeeindiging.

## 6. Beheer en monitoring

UrbanPixels Admin ondersteunt:

- Gebruikersoverzicht.
- Abonnementsoverzicht.
- API-key-status.
- Datasetstatus.
- Billing-notificaties.
- Synchronisatiewachtrijen.
- Technische signalen.

De beheeromgeving werkt met read-only toegang.

Broncode UrbanPixels Admin is opgeslagen
in een private GitHub-repository.

## 7. Testbeperkingen en bevindingen

### Stripe-tijdsimulatie

Stripe Sandbox is vooruitgezet naar januari,
februari en maart 2027.

De applicatieserver bleef op de werkelijke datum
27 december 2026 staan.

De gesimuleerde abonnementsperioden lagen
daardoor in de toekomst ten opzichte van
de applicatieserver.

De correcte verwerking van verlenging,
betalingsachterstand, betalingsherstel en
beeindiging is aangetoond.

Het effectieve behoud en herstel van API-toegang
gedurende die gesimuleerde perioden is niet
afzonderlijk end-to-end aangetoond.

Ook kan de uiteindelijke HTTP 401 niet op zichzelf
bewijzen dat uitsluitend de betalingsachterstand
of abonnementsbeeindiging de blokkade veroorzaakte.

Deze scenario's vereisen aanvullende verificatie
met een consistente tijdreferentie.

### Voorbeelddata

De vier datasetmappen bevatten bewust dezelfde
kleine voorbeeldtileset.

De tests betreffen distributie en autorisatie,
niet de inhoudelijke kwaliteit of landelijke dekking.

Landelijke datasets en conformiteit met de
3D Tiles-specificatie afzonderlijk valideren.

### Administratieve bevinding

Het veld cancelled_at blijft leeg nadat
het abonnement de status cancelled heeft gekregen.

Nader onderzoeken.

### Klantinterface

Technische begrippen zoals Cloudflare,
KV-namespace, synchronisatieversies en
edge-locaties vervangen door klantvriendelijke teksten.

### TEST-toegang

Wisselende IPv6-adressen maken de huidige
IP-allowlist onderhoudsgevoelig.

Structurele toegangsbeveiliging verbeteren.

### Opruimen

Tijdelijke TEST-integratie in de publieke
3DCityTour-viewer verwijderen.

## 8. Vervolgwerkzaamheden

- Klantvriendelijke accountteksten.
- Open Urban Platform vermelden.
- Ad-hoc tilesetfunctionaliteit van 3DCityTour vermelden.
- Rotterdam Unity-toolkit vermelden.
- Cookie- en privacycontrole.
- Voucherfunctionaliteit voor 100 procent korting.
- Security hardening.
- Landelijke datasets valideren en publiceren.
- Productie-infrastructuur en productieacceptatie.

## 9. Conclusie

De technische samenwerking tussen
3DTilesNederland, Billing Service, Stripe Sandbox,
Cloudflare KV, Cloudflare Workers, objectstorage
en 3DCityTour is in TEST aangetoond.

De uitgevoerde acceptatiereeks is afgerond
met de hierboven beschreven testbeperkingen.

Dit verslag vormt geen goedkeuring voor
commerciele productie.
