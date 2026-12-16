<?php
declare(strict_types=1);
require_once __DIR__ . '/../../lib/ApiResponse.php';
require_once __DIR__ . '/../../lib/ApiRequest.php';
try {
    require_once __DIR__ . '/../../lib/PasswordResetService.php';
    require_once __DIR__ . '/../../lib/CsrfProtection.php';
    require_once __DIR__ . '/../../lib/RateLimiter.php';
    if (getenv('APP_ENV') !== 'local' || PHP_SAPI !== 'cli-server') {
        ApiResponse::error('RESET_UNAVAILABLE','Password reset is not available yet.',503);
    }
    ApiRequest::requireMethod('GET','POST');
    if (ApiRequest::method() === 'GET') {
        $nonce = base64_encode(random_bytes(24));
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
        echo '<!doctype html><html lang="nl"><meta charset="utf-8"><title>3DTilesNederland</title><h1>Wachtwoord herstellen / Reset password</h1><label>Nieuw wachtwoord / New password <input id="password" type="password" autocomplete="new-password"></label><p><label>Herhaal / Repeat <input id="confirm" type="password" autocomplete="new-password"></label></p><button id="verify" disabled>Opslaan / Save</button><p id="status" role="status"></p><script nonce="'.$nonce.'">';
        echo <<<'JS'
const token = new URLSearchParams(location.hash.slice(1)).get('token');
history.replaceState(null, '', location.pathname);
const button = document.getElementById('verify');
const status = document.getElementById('status');
if (token && /^[a-f0-9]{64}$/.test(token)) button.disabled = false;
else status.textContent = 'Ongeldige link / Invalid link';
button.addEventListener('click', async () => {
    const password = document.getElementById("password").value;
    if (password !== document.getElementById("confirm").value) { status.textContent = "Wachtwoorden verschillen / Passwords differ"; return; }
    button.disabled = true;
    try {
        const csrf = await fetch('/api/account/csrf.php', {cache:'no-store'}).then(r => r.json());
        const response = await fetch(location.pathname, {method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':csrf.data.csrf_token}, body:JSON.stringify({token,password})});
        const result = await response.json();
        status.textContent = result.ok ? 'Wachtwoord gewijzigd / Password changed' : 'Herstel mislukt / Reset failed';
        if (result.ok) { document.getElementById('password').value = ''; document.getElementById('confirm').value = ''; } else button.disabled = false;
    } catch { status.textContent = 'Verbinding mislukt / Connection failed'; button.disabled = false; }
});
JS;
        echo '</script></html>';
        exit;
    }
    CsrfProtection::requireValid();
    session_write_close();
    $pdo = database_pdo();
    RateLimiter::enforce('auth.password_reset_attempt',10,900,$pdo);
    AuditLog::write(eventType:'auth.password_reset_attempt',pdo:$pdo);
    $input = ApiRequest::json();
    $pdo->beginTransaction();
    try {
        $ok = is_string($input['token'] ?? null) && is_string($input['password'] ?? null) && PasswordResetService::reset($pdo,$input['token'],$input['password']);
        if ($ok) $pdo->commit(); else $pdo->rollBack();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (!$ok) ApiResponse::error('INVALID_RESET_TOKEN','Invalid or expired reset token.',400);
    ApiResponse::success(['message'=>'Password changed.']);
} catch (InvalidArgumentException $e) {
    ApiResponse::error('INVALID_PASSWORD','Password must contain at least 12 characters and at most 72 UTF-8 bytes.',400);
} catch (Throwable $e) {
    error_log('Password reset failed.');
    ApiResponse::error('INTERNAL_ERROR','An internal error occurred.',500);
}
