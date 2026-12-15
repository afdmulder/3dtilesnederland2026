<?php
declare(strict_types=1);

require_once __DIR__ . '/Uuid.php';
require_once __DIR__ . '/AuditLog.php';

final class AccountService
{
    /************************************************************************
     * Provision a personal account inside the caller's transaction.
     * The caller must commit on success or roll back on any exception.
     ************************************************************************/
    public static function createPersonalAccount(
        PDO $pdo,
        int $userId,
        string $name
    ): array {
        if (!$pdo->inTransaction()) {
            throw new LogicException('An active transaction is required.');
        }
        $name = trim($name);
        if ($userId <= 0 || $name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name, 'UTF-8') > 150) {
            throw new InvalidArgumentException('Invalid account parameters.');
        }

        //--------------------------------------------------
        // Serialize personal account creation for this user
        //--------------------------------------------------
        $statement = $pdo->prepare('SELECT status FROM users WHERE id = ? FOR UPDATE');
        $statement->execute([$userId]);
        $status = $statement->fetchColumn();
        if (!in_array($status, ['pending', 'active'], true)) {
            throw new DomainException('User is not eligible for account creation.');
        }
        $statement = $pdo->prepare("SELECT a.id FROM accounts a JOIN account_members m ON m.account_id = a.id WHERE m.user_id = ? AND m.role = 'owner' AND a.account_type = 'personal' LIMIT 1 FOR UPDATE");
        $statement->execute([$userId]);
        if ($statement->fetchColumn() !== false) {
            throw new DomainException('Personal account already exists.');
        }

        //--------------------------------------------------
        // Resolve the default subscription plan
        //--------------------------------------------------
        $statement = $pdo->prepare("SELECT id FROM subscription_plans WHERE code = 'FREE' AND active = 1 AND api_access_enabled = 0 AND price_monthly_cents = 0 LOCK IN SHARE MODE");
        $statement->execute();
        $planId = $statement->fetchColumn();
        if ($planId === false) {
            throw new RuntimeException('Default FREE plan unavailable.');
        }

        //--------------------------------------------------
        // Create account, owner membership and subscription
        //--------------------------------------------------
        $uuid = Uuid::v4();
        $statement = $pdo->prepare("INSERT INTO accounts (uuid, name, account_type, status) VALUES (?, ?, 'personal', 'active')");
        $statement->execute([$uuid, $name]);
        $accountId = (int) $pdo->lastInsertId();
        $statement = $pdo->prepare("INSERT INTO account_members (account_id, user_id, role) VALUES (?, ?, 'owner')");
        $statement->execute([$accountId, $userId]);
        $statement = $pdo->prepare("INSERT INTO account_subscriptions (account_id, subscription_plan_id, status) VALUES (?, ?, 'free')");
        $statement->execute([$accountId, $planId]);

        //--------------------------------------------------
        // Record account creation in the same transaction
        //--------------------------------------------------
        AuditLog::write(eventType: 'account.created', userId: $userId, entityType: 'account', entityUuid: $uuid, metadata: ['account_type' => 'personal', 'plan' => 'FREE'], pdo: $pdo);
        return ['id' => $accountId, 'uuid' => $uuid, 'name' => $name, 'role' => 'owner', 'plan' => 'FREE'];
    }
}
