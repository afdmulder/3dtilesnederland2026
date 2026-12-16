<?php
declare(strict_types=1);
require_once __DIR__ . '/../../lib/ApiResponse.php';
require_once __DIR__ . '/../../lib/ApiRequest.php';
try {
    require_once __DIR__ . '/../../lib/PasswordResetService.php';
    require_once __DIR__ . '/../../lib/RateLimiter.php';
    require_once __DIR__ . '/../../lib/CsrfProtection.php';
    ApiRequest::requireMethod('POST');
    CsrfProtection::requireValid();
    session_write_close();
    // Password reset request remains local-only until production hardening is complete.
    if (getenv('APP_ENV') !== 'local' || PHP_SAPI !== 'cli-server') {
        ApiResponse::error('RESET_UNAVAILABLE','Password reset is not available yet.',503);
    }
    $pdo = database_pdo();
    RateLimiter::enforce('auth.password_reset_request_attempt',5,3600,$pdo);
    AuditLog::write(eventType: 'auth.password_reset_request_attempt', pdo: $pdo);
    $input = ApiRequest::json();
    $result = null;
    $pdo->beginTransaction();
    try {
        $result = PasswordResetService::request($pdo, is_string($input['email'] ?? null) ? $input['email'] : '');
        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if ($result !== null) {
        try {
            require_once __DIR__ . '/../../lib/MailService.php';
            require_once __DIR__ . '/../../lib/MailTemplates.php';
            $language = ($input['language'] ?? 'nl') === 'en' ? 'en' : 'nl';
            $url = 'http://127.0.0.1:8080/api/account/reset-password.php#token=' . $result['reset_token'];
            $message = MailTemplates::passwordReset($language, $url);
            (new MailService())->send($result['email'], $message['subject'], $message['html'], $message['text']);
        } catch (Throwable $e) {
            // Token replacement is committed. Never log the token or SMTP diagnostics.
            error_log('Password reset mail failed.');
        }
        unset($result);
    }
    ApiResponse::success(['message'=>'Password reset request received.'],202);
} catch (InvalidArgumentException $e) {
    ApiResponse::error('INVALID_EMAIL',$e->getMessage(),400);
} catch (Throwable $e) {
    error_log('Password reset request failed.');
    ApiResponse::error('INTERNAL_ERROR','An internal error occurred.',500);
}
