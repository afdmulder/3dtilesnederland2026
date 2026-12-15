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
}
