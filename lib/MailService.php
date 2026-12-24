<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/MailRouting.php';

use PHPMailer\PHPMailer\PHPMailer;

final class MailService
{
    //--------------------------------------------------
    // Explicit opt-in and encrypted SMTP configuration
    //--------------------------------------------------
    private static function required(string $key): string
    {
        $value = getenv($key);
        if ($value === false || trim($value) === '') {
            throw new RuntimeException('Missing mail setting: ' . $key);
        }
        return $value;
    }

    public function send(string $to, string $subject, string $html, string $text): void
    {
        if (getenv('MAIL_ENABLED') !== 'true') {
            throw new RuntimeException('Mail delivery is disabled.');
        }
        $environment = getenv('APP_ENV');
        $route = MailRouting::resolve(
            $environment,
            getenv('MAIL_REDIRECT_TO'),
            $to,
            $subject,
            $html,
            $text
        );
        $host = self::required('SMTP_HOST');
        $port = self::required('SMTP_PORT');
        $encryption = self::required('SMTP_ENCRYPTION');
        if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $host) ||
            !in_array([$encryption, $port], [['smtps', '465'], ['starttls', '587']], true)) {
            throw new RuntimeException('Invalid encrypted SMTP configuration.');
        }
        $username = self::required('SMTP_USERNAME');
        $password = self::required('SMTP_PASSWORD');
        $from = self::required('MAIL_FROM_ADDRESS');
        $name = self::required('MAIL_FROM_NAME');
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Invalid sender address.');
        }
        //--------------------------------------------------
        // Send without exposing credentials or message content
        //--------------------------------------------------
        try {
            $mail = new PHPMailer(true);
            $mail->isSMTP();
            $mail->Host = $host;
            $mail->Port = (int)$port;
            $mail->SMTPAuth = true;
            $mail->Username = $username;
            $mail->Password = $password;
            $mail->SMTPSecure = $encryption === 'smtps' ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
            $mail->SMTPDebug = 0;
            $mail->Timeout = 20;
            $mail->SMTPOptions = ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]];
            $mail->CharSet = 'UTF-8';
            $mail->setFrom($from, $name);
            $mail->addAddress($route['to']);
            $mail->isHTML(true);
            $mail->Subject = $route['subject'];
            $mail->Body = $route['html'];
            $mail->AltBody = $route['text'];
            if (!$mail->send()) {
                throw new RuntimeException('SMTP send failed.');
            }
            // Do not log recipients, tokens, body or SMTP credentials.
            error_log('MAIL_ACCEPTED app=3dtilesnederland env=' . $environment
                . ' redirected=' . ($environment === 'prod' ? 'no' : 'yes'));
        } catch (Throwable $e) {
            error_log('MAIL_FAILED app=3dtilesnederland env=' . $environment);

            //--------------------------------------------------
            // SMTP diagnostics for local CLI testing only
            //--------------------------------------------------

            if (PHP_SAPI === 'cli' && getenv('APP_ENV') === 'local') {
                throw new RuntimeException(
                    'SMTP delivery failed: ' . $e->getMessage(),
                    0,
                    $e
                );
            }

            throw new RuntimeException(
                'SMTP delivery failed. Check mailbox settings and connectivity.'
            );
        }
    }
}
