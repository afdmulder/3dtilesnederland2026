<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/ApiResponse.php';
require_once __DIR__.'/../../lib/ApiRequest.php';
//--------------------------------------------------
// Security response headers
//--------------------------------------------------

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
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
    $pdo = database_pdo();
    RateLimiter::enforceAndRegister('auth.google_callback_attempt', 10, 900, $pdo);
    $context=$tx['context']; $current=AuthSession::current($pdo); $link=null;
    if (getenv('APP_ENV') === 'test' && ($context['mode'] ?? null) !== 'login') {
        throw new DomainException('Account linking unavailable in TEST.');
    }
    if ($context['mode']==='link') {
        if (!$current||(int)$current['id']!==$context['id']||(string)$current['session_version']!==$context['session_version']) throw new DomainException('Session changed.');
        $link=$current;
    } elseif ($current) throw new DomainException('Session changed.');
    $identity=GoogleOAuthService::exchange($config,$tx,$code);
    $pdo->beginTransaction();
    try { $u=GoogleAuthenticationService::authenticate($pdo,$identity,$link); $pdo->commit(); }
    catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    //--------------------------------------------------
    // Establish authenticated session
    //--------------------------------------------------

    AuthSession::establish($u);

    session_write_close();

    //--------------------------------------------------
    // Redirect authenticated user
    //--------------------------------------------------

    header('Location: /account/', true, 303);

    exit;
} catch (DomainException $e) { ApiResponse::error('GOOGLE_AUTH_FAILED','Google authentication failed or explicit account linking is required.',403); }
catch (Throwable $e) { error_log('Google callback failed.'); ApiResponse::error('INTERNAL_ERROR','An internal error occurred.',500); }
