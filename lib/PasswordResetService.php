<?php
declare(strict_types=1);
require_once __DIR__.'/AuthTokenService.php';
require_once __DIR__.'/AccountAuthentication.php';
require_once __DIR__.'/AuditLog.php';

final class PasswordResetService
{
    private static function eligible(PDO $pdo, array|false $user): bool
    {
        if (!$user || $user['status'] !== 'active' || $user['email_verified_at'] === null || !$user['password_hash']) return false;
        $s = $pdo->prepare("SELECT id FROM user_identities WHERE user_id=? AND provider='local' FOR UPDATE");
        $s->execute([$user['id']]);
        return $s->fetchColumn() !== false;
    }

    private static function expire(PDO $pdo, int $id): void
    {
        $s = $pdo->prepare("UPDATE auth_tokens SET expires_at=UTC_TIMESTAMP() WHERE user_id=? AND token_type='password_reset' AND used_at IS NULL AND expires_at>UTC_TIMESTAMP()");
        $s->execute([$id]);
    }

    //--------------------------------------------------
    // Lock user first; serialize issuance and consumption
    //--------------------------------------------------
    public static function request(PDO $pdo, string $email): ?array
    {
        if (!$pdo->inTransaction()) throw new LogicException('Transaction required.');
        $email = strtolower(trim($email));
        if (strlen($email)>255 || !filter_var($email,FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Invalid email address.');
        $s = $pdo->prepare('SELECT id,uuid,email,status,email_verified_at,password_hash FROM users WHERE email=? FOR UPDATE');
        $s->execute([$email]); $u = $s->fetch();
        if (!self::eligible($pdo,$u)) return null;
        $id = (int)$u['id'];
        $s = $pdo->prepare("SELECT id, created_at>=TIMESTAMPADD(SECOND,-60,UTC_TIMESTAMP()) AS recent FROM auth_tokens WHERE user_id=? AND token_type='password_reset' AND created_at>=TIMESTAMPADD(HOUR,-1,UTC_TIMESTAMP()) FOR UPDATE");
        $s->execute([$id]); $rows = $s->fetchAll();
        if (count($rows)>=5) return null;
        foreach ($rows as $row) if ((int)$row['recent']===1) return null;
        self::expire($pdo,$id);
        $token = AuthTokenService::createPasswordReset($pdo,$id);
        AuditLog::write(eventType:'auth.password_reset_requested',userId:$id,entityType:'user',entityUuid:$u['uuid'],pdo:$pdo);
        return ['email'=>$u['email'],'reset_token'=>$token];
    }

    //--------------------------------------------------
    // Consume token and invalidate all authenticated sessions
    //--------------------------------------------------
    public static function reset(PDO $pdo, string $token, string $password): bool
    {
        if (!$pdo->inTransaction()) throw new LogicException('Transaction required.');
        if (!preg_match('/^[a-f0-9]{64}$/D',$token)) return false;
        $s = $pdo->prepare("SELECT id,user_id FROM auth_tokens WHERE token_hash=? AND token_type='password_reset' AND used_at IS NULL AND expires_at>UTC_TIMESTAMP()");
        $s->execute([hash('sha256',$token)]); $t = $s->fetch();
        if (!$t) return false;
        $s = $pdo->prepare('SELECT id,uuid,status,email_verified_at,password_hash FROM users WHERE id=? FOR UPDATE');
        $s->execute([$t['user_id']]); $u = $s->fetch();
        if (!self::eligible($pdo,$u)) return false;
        $s = $pdo->prepare("SELECT id FROM auth_tokens WHERE id=? AND token_type='password_reset' AND used_at IS NULL AND expires_at>UTC_TIMESTAMP() FOR UPDATE");
        $s->execute([$t['id']]); if ($s->fetchColumn()===false) return false;
        $hash = AccountAuthentication::hashPassword($password);
        $s = $pdo->prepare('UPDATE auth_tokens SET used_at=UTC_TIMESTAMP() WHERE id=? AND used_at IS NULL AND expires_at>UTC_TIMESTAMP()');
        $s->execute([$t['id']]); if ($s->rowCount()!==1) return false;
        $s = $pdo->prepare('UPDATE users SET password_hash=?,session_version=session_version+1 WHERE id=?');
        $s->execute([$hash,$u['id']]);
        if ($s->rowCount()!==1) throw new RuntimeException('Password update failed.');
        self::expire($pdo,(int)$u['id']);
        AuditLog::write(eventType:'auth.password_reset_completed',userId:(int)$u['id'],entityType:'user',entityUuid:$u['uuid'],pdo:$pdo);
        return true;
    }
}
