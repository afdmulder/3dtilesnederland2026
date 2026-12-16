<?php
declare(strict_types=1);

final class AuthTokenService
{
    public static function createEmailVerification(PDO $pdo, int $userId): string
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('An active transaction is required.');
        }
        $token = bin2hex(random_bytes(32));
        $statement = $pdo->prepare("INSERT INTO auth_tokens (user_id, token_hash, token_type, expires_at) VALUES (?, ?, 'email_verification', TIMESTAMPADD(HOUR, 24, UTC_TIMESTAMP()))");
        $statement->execute([$userId, hash('sha256', $token)]);
        return $token;
    }
    //--------------------------------------------------
    // Issue a one-hour password reset token
    //--------------------------------------------------
    public static function createPasswordReset(PDO $pdo, int $userId): string
    {
        if (!$pdo->inTransaction()) throw new LogicException('Transaction required.');
        $token = bin2hex(random_bytes(32));
        $s = $pdo->prepare("INSERT INTO auth_tokens (user_id,token_hash,token_type,expires_at) VALUES (?,?,'password_reset',TIMESTAMPADD(HOUR,1,UTC_TIMESTAMP()))");
        $s->execute([$userId,hash('sha256',$token)]);
        return $token;
    }
}
