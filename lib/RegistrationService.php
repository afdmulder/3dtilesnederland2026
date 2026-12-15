<?php
declare(strict_types=1);
require_once __DIR__ . '/AccountService.php';
require_once __DIR__ . '/AccountAuthentication.php';
require_once __DIR__ . '/AuthTokenService.php';

final class RegistrationService
{
    /************************************************************************
     * Validate registration and provision all records in caller transaction.
     * The raw token is internal only; never return it to an HTTP client.
     ************************************************************************/
    public static function register(PDO $pdo, array $input): array
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('An active transaction is required.');
        }
        foreach (['email', 'password', 'display_name'] as $field) {
            if (!isset($input[$field]) || !is_string($input[$field])) {
                throw new InvalidArgumentException('Missing or invalid registration field.');
            }
        }
        $email = strtolower(trim($input['email']));
        $name = trim($input['display_name']);
        if (strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid email address.');
        }
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 150 || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            throw new InvalidArgumentException('Invalid display name.');
        }
        $hash = AccountAuthentication::hashPassword($input['password']);
        $uuid = Uuid::v4();
        //--------------------------------------------------
        // Create pending user and local identity
        //--------------------------------------------------
        $statement = $pdo->prepare("INSERT INTO users (uuid,email,password_hash,display_name,status) VALUES (?,?,?,?,'pending')");
        try {
            $statement->execute([$uuid,$email,$hash,$name]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new DomainException('Registration unavailable.', 0, $e);
            }
            throw $e;
        }
        $userId = (int)$pdo->lastInsertId();
        $statement = $pdo->prepare("INSERT INTO user_identities (user_id,provider,provider_user_id,email) VALUES (?,'local',?,?)");
        $statement->execute([$userId,$uuid,$email]);
        $account = AccountService::createPersonalAccount($pdo,$userId,$name);
        $token = AuthTokenService::createEmailVerification($pdo,$userId);
        AuditLog::write(eventType: 'user.registered', userId: $userId, entityType: 'user', entityUuid: $uuid, pdo: $pdo);
        return ['user_id'=>$userId,'user_uuid'=>$uuid,'email'=>$email,'account'=>$account,'verification_token'=>$token];
    }
}
