<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/ApiResponse.php';
require_once __DIR__.'/../../lib/ApiRequest.php';
header('Referrer-Policy: no-referrer');
try {
    require_once __DIR__.'/../../config/google.php';
    require_once __DIR__.'/../../lib/AuthSession.php';
    require_once __DIR__.'/../../lib/GoogleOAuthService.php';
    require_once __DIR__.'/../../lib/GoogleAuthenticationService.php';
    require_once __DIR__.'/../../lib/RateLimiter.php';
    $config=google_config(); ApiRequest::requireMethod('GET'); start_app_session();
    $tx=GoogleOAuthService::consume($_GET['state']??null);
    $code=$_GET['code']??null;
    if (isset($_GET['error'])||!is_string($code)||$code===''||strlen($code)>4096) throw new DomainException('Authorization failed.');
    $pdo=database_pdo(); RateLimiter::enforce('auth.google_callback_attempt',10,900,$pdo);
    AuditLog::write(eventType:'auth.google_callback_attempt',pdo:$pdo);
    $context=$tx['context']; $current=AuthSession::current($pdo); $link=null;
    if ($context['mode']==='link') {
        if (!$current||(int)$current['id']!==$context['id']||(string)$current['session_version']!==$context['session_version']) throw new DomainException('Session changed.');
        $link=$current;
    } elseif ($current) throw new DomainException('Session changed.');
    $identity=GoogleOAuthService::exchange($config,$tx,$code);
    $pdo->beginTransaction();
    try { $u=GoogleAuthenticationService::authenticate($pdo,$identity,$link); $pdo->commit(); }
    catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    AuthSession::establish($u); session_write_close();
    header('Cache-Control: no-store'); header('Location: /api/account/me.php',true,303);
} catch (DomainException $e) { ApiResponse::error('GOOGLE_AUTH_FAILED','Google authentication failed or explicit account linking is required.',403); }
catch (Throwable $e) { error_log('Google callback failed.'); ApiResponse::error('INTERNAL_ERROR','An internal error occurred.',500); }
