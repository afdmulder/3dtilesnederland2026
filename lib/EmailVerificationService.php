<?php
declare(strict_types=1);
require_once __DIR__ . '/AuditLog.php';

final class EmailVerificationService
{
    //--------------------------------------------------
    // Consume a valid token and activate a pending user atomically
    //--------------------------------------------------
    public static function verify(PDO $pdo, string $token): bool
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('An active transaction is required.');
        }
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return false;
        }
        $s = $pdo->prepare("SELECT id,user_id FROM auth_tokens WHERE token_hash=? AND token_type='email_verification' AND used_at IS NULL AND expires_at>UTC_TIMESTAMP() FOR UPDATE");
        $s->execute([hash('sha256', $token)]);
        $t = $s->fetch();
        if (!$t) return false;
        $s = $pdo->prepare('SELECT uuid,status,email_verified_at FROM users WHERE id=? FOR UPDATE');
        $s->execute([$t['user_id']]);
        $u = $s->fetch();
        if (!$u || $u['status'] !== 'pending' || $u['email_verified_at'] !== null) return false;
        $s = $pdo->prepare("UPDATE auth_tokens SET used_at=UTC_TIMESTAMP() WHERE id=? AND used_at IS NULL AND expires_at>UTC_TIMESTAMP()");
        $s->execute([$t['id']]);
        if ($s->rowCount() !== 1) return false;
        $s = $pdo->prepare("UPDATE users SET status='active',email_verified_at=UTC_TIMESTAMP() WHERE id=? AND status='pending'");
        $s->execute([$t['user_id']]);
        if ($s->rowCount() !== 1) throw new RuntimeException('Activation failed.');
        AuditLog::write(eventType: 'user.email_verified', userId: (int)$t['user_id'], entityType: 'user', entityUuid: $u['uuid'], pdo: $pdo);
        return true;
    }
}
