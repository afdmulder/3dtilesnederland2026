# Veilige e-mailroutering

De MailService gebruikt de bestaande bootstrap en MAIL_ENABLED-instelling.
De router bepaalt het enige SMTP-adres vóór de SMTP-verbinding.

| APP_ENV | Bestemming |
| --- | --- |
| local | MAIL_REDIRECT_TO, verplicht indien mail enabled |
| test | MAIL_REDIRECT_TO, verplicht indien mail enabled |
| prod | oorspronkelijke klant; MAIL_REDIRECT_TO wordt genegeerd |

LOCAL/TEST: prefix [LOCAL] of [TEST], oorspronkelijke ontvanger in beide
versies van de mail; nooit CC/BCC naar de oorspronkelijke ontvanger. Lege of
ongeldige omleiding blokkeert verzending. Onbekende omgeving blokkeert verzending.
SMTP TLS-configuratie, credentials en bestaande opt-in blijven ongewijzigd.
Gebruik uitsluitend een eigen beveiligde mailbox voor omgeleide testberichten.
De SMTP-statuslog geeft alleen app, omgeving en resultaat, geen e-mailadres,
inhoud of token. MAIL_ACCEPTED betekent acceptatie door SMTP, niet gegarandeerde
aflevering. De bestaande CLI-foutdiagnostiek blijft lokaal beschikbaar.
E-mailtokens blijven gevoelig; deel de volledige verificatielink niet in logs of chat.

## Instellingen

Onderhoud .env lokaal en voeg (met het eigen mailboxadres) toe:

    MAIL_REDIRECT_TO=eigen-testmailbox@example.com

Voor TEST de eigen .env.test onderhouden en later zelf kopiëren.
Laat PROD onveranderd; er wordt geen productie-authenticatie geactiveerd.

## Controle

    php -l lib/MailRouting.php
    php -l lib/MailService.php
    php scripts/test-mail-routing.php
    php scripts/test-mail-service.php

Bovenstaande tests sturen geen mail. Na het instellen van je eigen testmailbox:

    php scripts/test-mail-service.php --send linda@example.com nl

Verifieer in jouw eigen mailbox dat het onderwerp [LOCAL] bevat en het
oorspronkelijke adres linda@example.com vermeld wordt. Test daarna registratie.
