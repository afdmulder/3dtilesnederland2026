<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/ApiResponse.php';
require_once __DIR__.'/../../lib/ApiRequest.php';
try {
    require_once __DIR__.'/../../config/google.php';
    require_once __DIR__.'/../../lib/AuthSession.php';
    require_once __DIR__.'/../../lib/GoogleOAuthService.php';
    require_once __DIR__.'/../../lib/RateLimiter.php';
    require_once __DIR__.'/../../lib/AuditLog.php';
    if (getenv('APP_ENV') !== 'local' || PHP_SAPI !== 'cli-server') {
        throw new DomainException('Google linking unavailable.');
    }
    $config=google_config();
    ApiRequest::requireMethod('POST'); CsrfProtection::requireValid();
    $pdo=database_pdo(); $u=AuthSession::current($pdo);
    if (!$u) ApiResponse::error('UNAUTHENTICATED','Authentication required.',401);
    RateLimiter::enforceAndRegister(
        'auth.google_link_attempt',
        5,
        900,
        $pdo,
        (int) $u['id']
    );
    $input=ApiRequest::json(); $password=$input['password']??null;
    $s=$pdo->prepare("SELECT password_hash FROM users WHERE id=? AND status='active' AND session_version=? AND EXISTS (SELECT 1 FROM user_identities WHERE user_id=users.id AND provider='local')");
    $s->execute([$u['id'],$u['session_version']]); $hash=$s->fetchColumn();
    if (!is_string($password)||strlen($password)>72||str_contains($password,"\0")||!is_string($hash)||!password_verify($password,$hash)) ApiResponse::error('INVALID_CREDENTIALS','Reauthentication failed.',401);
    $url=GoogleOAuthService::begin($config,['mode'=>'link','id'=>(int)$u['id'],'session_version'=>(string)$u['session_version']]);
    session_write_close(); ApiResponse::success(['authorization_url'=>$url]);
} catch (DomainException $e) { ApiResponse::error('GOOGLE_UNAVAILABLE','Google authentication unavailable.',503); }
catch (Throwable $e) { error_log('Google link start failed.'); ApiResponse::error('INTERNAL_ERROR','An internal error occurred.',500); }
