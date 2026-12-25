<?php
declare(strict_types=1);
require_once __DIR__.'/../../lib/ApiResponse.php';
require_once __DIR__.'/../../lib/ApiRequest.php';
try {
    require_once __DIR__.'/../../config/google.php';
    require_once __DIR__.'/../../lib/AuthSession.php';
    require_once __DIR__.'/../../lib/GoogleOAuthService.php';
    require_once __DIR__.'/../../lib/RateLimiter.php';
    require_once __DIR__ . '/../../lib/AuditLog.php';
    $config=google_config();
    ApiRequest::requireMethod('GET','POST');
    header('Referrer-Policy: no-referrer');
    $json = ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
    if (ApiRequest::method() === 'GET' && $json) {
        ApiResponse::success(['available'=>true]);
    }
    start_app_session();
    if ($_SERVER['REQUEST_METHOD']==='GET') {
        $csrf=htmlspecialchars(CsrfProtection::token(),ENT_QUOTES,'UTF-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; form-action 'self' https://accounts.google.com; frame-ancestors 'none'; base-uri 'none'");
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Google login test</title><h1>3DTilesNederland</h1><form method="post"><input type="hidden" name="csrf" value="'.$csrf.'"><button>Sign in with Google</button></form></html>';
        exit;
    }
    if ($json) {
        CsrfProtection::requireValid();
        if (ApiRequest::json(256) !== []) ApiResponse::error('INVALID_REQUEST','Unexpected request body.',400);
    } elseif (!CsrfProtection::validate(is_string($_POST['csrf']??null)?$_POST['csrf']:null)) {
        ApiResponse::error('INVALID_CSRF_TOKEN','Invalid CSRF token.',403);
    }
    $pdo=database_pdo();
    if (AuthSession::current($pdo)) ApiResponse::error('ALREADY_AUTHENTICATED','Log out before signing in.',409);
    RateLimiter::enforceAndRegister('auth.google_start', 10, 900, $pdo);
    $url = GoogleOAuthService::begin($config, ['mode' => 'login']);

    session_write_close();

    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    if ($json) ApiResponse::success(['authorization_url'=>$url]);
    header('Location: ' . $url, true, 303);

    exit;

} catch (DomainException $e) {

    ApiResponse::error(
        'GOOGLE_UNAVAILABLE',
        'Google authentication unavailable.',
        503
    );

} catch (Throwable $e) {

    error_log('Google start failed.');

    ApiResponse::error(
        'INTERNAL_ERROR',
        'An internal error occurred.',
        500
    );
}
