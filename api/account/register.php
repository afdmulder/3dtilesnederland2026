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
    // Registration is local-only until email delivery and production limits exist.
    if (getenv('APP_ENV') !== 'local' || PHP_SAPI !== 'cli-server') {
        ApiResponse::error('REGISTRATION_UNAVAILABLE','Registration is not available yet.',503);
    }
    $pdo = database_pdo();
    RateLimiter::enforce('auth.registration_attempt',5,3600,$pdo);
    AuditLog::write(eventType: 'auth.registration_attempt', pdo: $pdo);
    $input = ApiRequest::json();
    $pdo->beginTransaction();
    try {
        $result = RegistrationService::register($pdo,$input);
        $pdo->commit();
        // Email delivery will be connected after commit in the next step.
        unset($result);
    } catch (DomainException $e) {
        $pdo->rollBack();
        // Same response for duplicate registration to avoid account enumeration.
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    ApiResponse::success(['message'=>'Registration request received.'],202);
} catch (InvalidArgumentException $e) {
    ApiResponse::error('INVALID_REGISTRATION',$e->getMessage(),400);
} catch (Throwable $e) {
    error_log('Registration processing failed.');
    ApiResponse::error('INTERNAL_ERROR','An internal error occurred.',500);
}
