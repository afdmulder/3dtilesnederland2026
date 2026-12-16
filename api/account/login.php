<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/ApiResponse.php';
require_once __DIR__.'/../../lib/ApiRequest.php';
try {
    require_once __DIR__.'/../../lib/LoginService.php';
    require_once __DIR__.'/../../lib/AuthSession.php';
    require_once __DIR__.'/../../lib/RateLimiter.php';
    ApiRequest::requireMethod('POST');
    CsrfProtection::requireValid();
    if (getenv('APP_ENV')!=='local' || PHP_SAPI!=='cli-server') ApiResponse::error('LOGIN_UNAVAILABLE','Login is not available yet.',503);
    $pdo=database_pdo();
    RateLimiter::enforce('auth.login_attempt',10,900,$pdo);
    AuditLog::write(eventType:'auth.login_attempt',pdo:$pdo);
    $input=ApiRequest::json();
    $pdo->beginTransaction();
    try {
        $u=LoginService::login($pdo,is_string($input['email']??null)?$input['email']:'',is_string($input['password']??null)?$input['password']:'');
        if (!$u) AuditLog::write(eventType:'auth.login_failed',pdo:$pdo);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    if (!$u) ApiResponse::error('INVALID_CREDENTIALS','Invalid email or password.',401);
    $csrf=AuthSession::establish($u);
    session_write_close();
    ApiResponse::success(['user'=>['id'=>(int)$u['id'],'uuid'=>$u['uuid'],'email'=>$u['email'],'display_name'=>$u['display_name']],'csrf_token'=>$csrf]);
} catch (Throwable $e) {
    error_log('Login processing failed.');
    ApiResponse::error('INTERNAL_ERROR','An internal error occurred.',500);
}
