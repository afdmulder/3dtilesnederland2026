<?php
declare(strict_types=1);
require_once __DIR__ . '/../../lib/ApiResponse.php';
require_once __DIR__ . '/../../lib/ApiRequest.php';
try {
    require_once __DIR__ . '/../../lib/EmailVerificationService.php';
    require_once __DIR__ . '/../../lib/CsrfProtection.php';
    require_once __DIR__ . '/../../lib/RateLimiter.php';
    if (getenv('APP_ENV') !== 'local' || PHP_SAPI !== 'cli-server') {
        ApiResponse::error('VERIFICATION_UNAVAILABLE','Verification is not available yet.',503);
    }
    ApiRequest::requireMethod('GET','POST');
    if (ApiRequest::method() === 'GET') {
        $nonce = base64_encode(random_bytes(24));
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
        echo '<!doctype html><html lang="nl"><meta charset="utf-8"><title>3DTilesNederland</title><h1>Bevestig je e-mailadres</h1><button id="verify" disabled>Bevestigen / Verify</button><p id="status" role="status"></p><script nonce="'.$nonce.'">';
        echo <<<'JS'
const token = new URLSearchParams(location.hash.slice(1)).get('token');
history.replaceState(null, '', location.pathname);
const button = document.getElementById('verify');
const status = document.getElementById('status');
if (token && /^[a-f0-9]{64}$/.test(token)) button.disabled = false;
else status.textContent = 'Ongeldige link / Invalid link';
button.addEventListener('click', async () => {
    button.disabled = true;
    try {
        const csrf = await fetch('/api/account/csrf.php', {cache:'no-store'}).then(r => r.json());
        const response = await fetch(location.pathname, {method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':csrf.data.csrf_token}, body:JSON.stringify({token})});
        const result = await response.json();
        status.textContent = result.ok ? 'E-mailadres bevestigd / Email verified' : 'Verificatie mislukt / Verification failed';
    } catch { status.textContent = 'Verbinding mislukt / Connection failed'; button.disabled = false; }
});
JS;
        echo '</script></html>';
        exit;
    }
    CsrfProtection::requireValid();
    session_write_close();
    $pdo = database_pdo();
    RateLimiter::enforce('auth.verification_attempt',20,3600,$pdo);
    AuditLog::write(eventType:'auth.verification_attempt',pdo:$pdo);
    $input = ApiRequest::json();
    $pdo->beginTransaction();
    try {
        $ok = is_string($input['token'] ?? null) && EmailVerificationService::verify($pdo,$input['token']);
        if ($ok) $pdo->commit(); else $pdo->rollBack();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (!$ok) ApiResponse::error('INVALID_VERIFICATION_TOKEN','Invalid or expired verification token.',400);
    ApiResponse::success(['message'=>'Email verified.']);
} catch (Throwable $e) {
    error_log('Email verification failed.');
    ApiResponse::error('INTERNAL_ERROR','An internal error occurred.',500);
}
