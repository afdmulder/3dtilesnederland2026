<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/MailTemplates.php';

try {
    foreach (['nl', 'en'] as $language) {
        $message = MailTemplates::smtpTest($language);
        if (empty($message['subject']) || empty($message['html']) || empty($message['text'])) {
            throw new RuntimeException('Template test failed.');
        }
        $url = 'https://example.com/verify?a=1&b=2';
        $message = MailTemplates::verification($language, $url);
        if (!str_contains($message['html'], 'a=1&amp;b=2') || !str_contains($message['text'], $url)) {
            throw new RuntimeException('Verification template test failed.');
        }
        echo "Templates ($language): OK\n";
    }
    if ($argc === 1) {
        echo "No email sent. Use --send <recipient> [nl|en] for SMTP testing.\n";
        exit(0);
    }
    if ($argv[1] !== '--send' || $argc < 3 || $argc > 4 || !filter_var($argv[2], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Usage: php scripts/test-mail-service.php --send <recipient> [nl|en]');
    }
    require_once __DIR__ . '/../lib/MailService.php';
    if (getenv('APP_ENV') !== 'local') {
        throw new RuntimeException('SMTP test is restricted to LOCAL.');
    }
    $message = MailTemplates::smtpTest($argv[3] ?? 'nl');
    (new MailService())->send($argv[2], $message['subject'], $message['html'], $message['text']);
    echo "SMTP server accepted message: OK\n";
    echo "Check the configured MAIL_REDIRECT_TO mailbox and spam folder.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Mail test failed.\n");
    fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
    exit(1);
}
