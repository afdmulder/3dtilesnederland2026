<?php
declare(strict_types=1);

final class MailTemplates
{
    //--------------------------------------------------
    // Bilingual SMTP test message
    //--------------------------------------------------
    public static function smtpTest(string $language): array
    {
        if (!in_array($language, ['nl', 'en'], true)) {
            throw new InvalidArgumentException('Unsupported language.');
        }
        $subject = $language === 'nl' ? '3DTilesNederland - SMTP-test' : '3DTilesNederland - SMTP test';
        $text = $language === 'nl' ? 'Dit is een testbericht van 3DTilesNederland. De SMTP-verzending werkt.' : 'This is a test message from 3DTilesNederland. SMTP delivery is working.';
        return self::message($subject, $text);
    }

    //--------------------------------------------------
    // Verification template; URL must be built by trusted application code
    //--------------------------------------------------
    public static function verification(string $language, string $url): array
    {
        if (!in_array($language, ['nl', 'en'], true) || !filter_var($url, FILTER_VALIDATE_URL) || (parse_url($url, PHP_URL_SCHEME) !== 'https' && !(getenv('APP_ENV') === 'local' && preg_match('~^http://127\.0\.0\.1:8080/api/account/verify-email\.php#token=[a-f0-9]{64}$~D', $url)))) {
            throw new InvalidArgumentException('Invalid verification template parameters.');
        }
        $subject = $language === 'nl' ? 'Bevestig je e-mailadres' : 'Verify your email address';
        $text = $language === 'nl' ? 'Bevestig je e-mailadres voor 3DTilesNederland. De link is 24 uur geldig. Heb je geen account aangevraagd? Negeer dan dit bericht.' : 'Verify your email address for 3DTilesNederland. The link is valid for 24 hours. If you did not request an account, ignore this message.';
        return self::message($subject, $text, $url);
    }

    public static function passwordReset(string $language, string $url): array
    {
        if (!in_array($language,['nl','en'],true) || !filter_var($url,FILTER_VALIDATE_URL) || (parse_url($url,PHP_URL_SCHEME) !== 'https' && !(getenv('APP_ENV') === 'local' && preg_match('~^http://127\.0\.0\.1:8080/api/account/reset-password\.php#token=[a-f0-9]{64}$~D',$url)))) {
            throw new InvalidArgumentException('Invalid reset template parameters.');
        }
        $subject = $language === 'nl' ? 'Wachtwoord herstellen' : 'Reset your password';
        $text = $language === 'nl' ? 'Stel een nieuw wachtwoord in voor 3DTilesNederland. De link is 60 minuten geldig en eenmalig bruikbaar. Heb je dit niet aangevraagd? Negeer dit bericht.' : 'Set a new password for 3DTilesNederland. This single-use link is valid for 60 minutes. If you did not request this, ignore this message.';
        return self::message($subject,$text,$url);
    }

    private static function message(string $subject, string $text, ?string $url = null): array
    {
        $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<h2>3DTilesNederland</h2><p>' . $escape($text) . '</p>';
        if ($url !== null) {
            $html .= '<p><a href="' . $escape($url) . '">' . $escape($subject) . '</a></p>';
            $text .= "\n\n" . $url;
        }
        return ['subject' => $subject, 'html' => $html, 'text' => $text];
    }
}
