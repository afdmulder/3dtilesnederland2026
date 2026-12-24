<?php
declare(strict_types=1);

/**
 * Resolve the one permitted recipient before any SMTP connection is opened.
 * No global state, mail transport or credentials are required here.
 */
final class MailRouting
{
    public static function resolve(
        string|false $environment,
        string|false $redirect,
        string $to,
        string $subject,
        string $html,
        string $text
    ): array {
        if (!in_array($environment, ['local', 'test', 'prod'], true)) {
            throw new RuntimeException('Invalid APP_ENV for mail.');
        }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $subject)) {
            throw new InvalidArgumentException('Invalid mail recipient or subject.');
        }
        if ($environment === 'prod') {
            return ['to' => $to, 'subject' => $subject, 'html' => $html, 'text' => $text];
        }

        // Fail closed: never fall back to the customer in LOCAL or TEST.
        if ($redirect === false || $redirect === '' || !filter_var($redirect, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Missing or invalid MAIL_REDIRECT_TO.');
        }
        $label = strtoupper($environment);
        $safeTo = htmlspecialchars($to, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return [
            'to' => $redirect,
            'subject' => '[' . $label . '] ' . $subject,
            'html' => '<p><strong>[' . $label . '] Testbericht – 3DTilesNederland</strong><br>'
                . 'Oorspronkelijke ontvanger: ' . $safeTo . '<br>'
                . 'Dit bericht is automatisch omgeleid.</p><hr>' . $html,
            'text' => '[' . $label . "] Testbericht – 3DTilesNederland\n"
                . "Oorspronkelijke ontvanger: {$to}\nDit bericht is automatisch omgeleid.\n\n" . $text,
        ];
    }
}
