<?php
declare(strict_types=1);
require_once __DIR__.'/CsrfProtection.php';
require_once __DIR__.'/../config/database.php';

final class AuthSession
{
    public static function establish(array $user): string
    {
        start_app_session();
        $_SESSION=[];
        if (!session_regenerate_id(true)) throw new RuntimeException('Session regeneration failed.');
        $_SESSION['auth']=['user_id'=>(int)$user['id'],'version'=>(string)$user['session_version'],'created_at'=>time(),'last_seen_at'=>time()];
        return CsrfProtection::rotate();
    }

    // Call on every protected endpoint, before authorization.
    public static function current(PDO $pdo): ?array
    {
        start_app_session();
        $a=$_SESSION['auth'] ?? null;
        if (!is_array($a)) return null;
        $now=time();
        if ($now-($a['last_seen_at']??0)>=SESSION_IDLE_TIMEOUT || $now-($a['created_at']??0)>=SESSION_ABSOLUTE_TIMEOUT) {
            unset($_SESSION['auth']); CsrfProtection::rotate(); return null;
        }
        $s=$pdo->prepare('SELECT id,uuid,email,display_name,status,email_verified_at,session_version FROM users WHERE id=?');
        $s->execute([$a['user_id']]); $u=$s->fetch();
        if (!$u || $u['status']!=='active' || $u['email_verified_at']===null || (string)$u['session_version']!==$a['version']) {
            unset($_SESSION['auth']); CsrfProtection::rotate(); return null;
        }
        $_SESSION['auth']['last_seen_at']=$now;
        return $u;
    }
    //--------------------------------------------------
    // Destroy the current session and expire its cookie
    //--------------------------------------------------

    public static function destroy(): void
    {
        start_app_session();
        $params = session_get_cookie_params();
        $name = session_name();
        $_SESSION = [];

        if (!session_destroy()) {
            throw new RuntimeException('Session destruction failed.');
        }

        if (!setcookie($name, '', [
            'expires' => time() - 3600,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'],
        ])) {
            throw new RuntimeException('Session cookie expiration failed.');
        }
        unset($_COOKIE[$name]);
    }
}
