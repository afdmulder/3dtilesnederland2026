<?php
declare(strict_types=1);
require_once __DIR__ . '/AuthTokenService.php';
require_once __DIR__ . '/AuditLog.php';

final class ResendVerificationService
{
    //--------------------------------------------------
    // Serialize token replacement with email verification
    //--------------------------------------------------
    public static function resend(PDO $pdo, string $email): ?array
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('An active transaction is required.');
        }
        $email = strtolower(trim($email));
        if (strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid email address.');
        }
        $s = $pdo->prepare('SELECT id,uuid,email,status,email_verified_at FROM users WHERE email=? FOR UPDATE');
        $s->execute([$email]);
        $user = $s->fetch();
        if (!$user || $user['status'] !== 'pending' || $user['email_verified_at'] !== null) {
            return null;
        }
        $id = (int)$user['id'];
        // Limit delivery per recipient, including requests from different IPs.
        $s = $pdo->prepare("SELECT COUNT(*) FROM auth_tokens WHERE user_id=? AND token_type='email_verification' AND created_at>=TIMESTAMPADD(MINUTE,-1,UTC_TIMESTAMP()) FOR UPDATE");
        $s->execute([$id]);
        if ((int)$s->fetchColumn() > 0) return null;
        $s = $pdo->prepare("SELECT COUNT(*) FROM auth_tokens WHERE user_id=? AND token_type='email_verification' AND created_at>=TIMESTAMPADD(HOUR,-1,UTC_TIMESTAMP()) FOR UPDATE");
        $s->execute([$id]);
        if ((int)$s->fetchColumn() >= 5) return null;
        //--------------------------------------------------
        // Expire previous tokens and issue a replacement atomically
        //--------------------------------------------------
        $s = $pdo->prepare("UPDATE auth_tokens SET expires_at=UTC_TIMESTAMP() WHERE user_id=? AND token_type='email_verification' AND used_at IS NULL AND expires_at>UTC_TIMESTAMP()");
        $s->execute([$id]);
        $token = AuthTokenService::createEmailVerification($pdo,$id);
        AuditLog::write(eventType:'user.verification_resent',userId:$id,entityType:'user',entityUuid:$user['uuid'],pdo:$pdo);
        return ['email'=>$user['email'],'verification_token'=>$token];
    }
}
