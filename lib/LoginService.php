<?php
declare(strict_types=1);
require_once __DIR__.'/AuditLog.php';

final class LoginService
{
    // Dummy bcrypt hash for unknown users (cost 12).
    private const DUMMY = '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';

    public static function login(PDO $pdo, string $email, string $password): ?array
    {
        if (!$pdo->inTransaction()) throw new LogicException('Transaction required.');
        $email = strtolower(trim($email));
        if (strlen($email)>255 || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($password)>72 || str_contains($password,"\0") || $password==='') return null;
        //--------------------------------------------------
        // Lock user and verify credentials
        //--------------------------------------------------
        $s=$pdo->prepare("SELECT id,uuid,email,display_name,status,email_verified_at,password_hash,session_version FROM users WHERE email=? FOR UPDATE");
        $s->execute([$email]); $u=$s->fetch();
        $hash=$u['password_hash'] ?? self::DUMMY;
        $valid=password_verify($password,$hash);
        if (!$u || !$valid || !$u['password_hash'] || $u['status']!=='active' || $u['email_verified_at']===null) return null;
        $s=$pdo->prepare("SELECT COUNT(*) FROM user_identities WHERE user_id=? AND provider='local'");
        $s->execute([$u['id']]); if (!(int)$s->fetchColumn()) return null;
        if (password_needs_rehash($hash,PASSWORD_BCRYPT)) $hash=password_hash($password,PASSWORD_BCRYPT);
        $s=$pdo->prepare('UPDATE users SET password_hash=?,login_count=login_count+1,last_login_at=UTC_TIMESTAMP() WHERE id=?');
        $s->execute([$hash,$u['id']]);
        AuditLog::write(eventType:'auth.login_success',userId:(int)$u['id'],entityType:'user',entityUuid:$u['uuid'],pdo:$pdo);
        unset($u['password_hash']);
        return $u;
    }
}
