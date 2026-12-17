<?php
declare(strict_types=1);
require_once __DIR__ . '/../../lib/ApiResponse.php';
require_once __DIR__ . '/../../lib/ApiRequest.php';
try {
    require_once __DIR__ . '/../../lib/RegistrationService.php';
    require_once __DIR__ . '/../../lib/RateLimiter.php';
    require_once __DIR__ . '/../../lib/CsrfProtection.php';
    ApiRequest::requireMethod('POST');
    CsrfProtection::requireValid();
    session_write_close();
    // Registration remains local-only until production hardening is complete.
    if (getenv('APP_ENV') !== 'local' || PHP_SAPI !== 'cli-server') {
        ApiResponse::error('REGISTRATION_UNAVAILABLE','Registration is not available yet.',503);
    }
    $pdo = database_pdo();
    RateLimiter::enforceAndRegister('auth.registration_attempt', 5, 3600, $pdo);
    $input = ApiRequest::json();
    $result = null;
    $pdo->beginTransaction();

    try {
        $result = RegistrationService::register($pdo,$input);
        $pdo->commit();

    } catch (DomainException $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        // Same response for duplicate registration to avoid account enumeration.

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }

    if ($result !== null) {
        try {
            require_once __DIR__ . '/../../lib/MailService.php';
            require_once __DIR__ . '/../../lib/MailTemplates.php';
            $language = ($input['language'] ?? 'nl') === 'en' ? 'en' : 'nl';
            $url = 'http://127.0.0.1:8080/api/account/verify-email.php#token=' . $result['verification_token'];
            $message = MailTemplates::verification($language, $url);
            (new MailService())->send($result['email'], $message['subject'], $message['html'], $message['text']);
        } catch (Throwable $e) {
            // Registration is already committed. Never log the token or SMTP diagnostics.
            error_log('Registration verification mail failed.');
        }
        unset($result);
    }
    ApiResponse::success(['message'=>'Registration request received.'],202);
} catch (InvalidArgumentException $e) {
    ApiResponse::error('INVALID_REGISTRATION',$e->getMessage(),400);
} catch (Throwable $e) {
    error_log('Registration processing failed.');
    ApiResponse::error('INTERNAL_ERROR','An internal error occurred.',500);
}
