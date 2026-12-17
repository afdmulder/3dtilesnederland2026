<?php

declare(strict_types=1);

final class AccountAuthorization
{
    //--------------------------------------------------
    // Require active account membership
    //--------------------------------------------------

    public static function requireMember(
        PDO $pdo,
        int $userId,
        int $accountId,
        bool $forUpdate = false,
        ?string $sessionVersion = null
    ): array {
        if ($userId <= 0 || $accountId <= 0) {
            throw new InvalidArgumentException(
                'Invalid authorization parameters.'
            );
        }

        if ($forUpdate && !$pdo->inTransaction()) {
            throw new LogicException(
                'An active transaction is required.'
            );
        }

        //--------------------------------------------------
        // Validate the authenticated user
        //--------------------------------------------------

        $sql = "
            SELECT
                id,
                status,
                email_verified_at,
                session_version
            FROM users
            WHERE id = ?
        ";

        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $statement = $pdo->prepare($sql);
        $statement->execute([$userId]);

        $user = $statement->fetch(PDO::FETCH_ASSOC);

        if (
            !$user
            || $user['status'] !== 'active'
            || $user['email_verified_at'] === null
            || (
                $sessionVersion !== null
                && (string) $user['session_version']
                    !== $sessionVersion
            )
        ) {
            throw new DomainException(
                'Account access denied.'
            );
        }

        //--------------------------------------------------
        // Resolve and validate the account
        //--------------------------------------------------

        $sql = "
            SELECT
                id,
                uuid,
                name,
                account_type,
                status
            FROM accounts
            WHERE id = ?
        ";

        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $statement = $pdo->prepare($sql);
        $statement->execute([$accountId]);

        $account = $statement->fetch(PDO::FETCH_ASSOC);

        if (!$account || $account['status'] !== 'active') {
            throw new DomainException(
                'Account access denied.'
            );
        }

        //--------------------------------------------------
        // Resolve the account membership
        //--------------------------------------------------

        $sql = "
            SELECT role
            FROM account_members
            WHERE account_id = ?
              AND user_id = ?
        ";

        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $statement = $pdo->prepare($sql);
        $statement->execute([$accountId, $userId]);

        $role = $statement->fetchColumn();

        if (!in_array(
            $role,
            ['owner', 'editor', 'viewer'],
            true
        )) {
            throw new DomainException(
                'Account access denied.'
            );
        }

        //--------------------------------------------------
        // Return authorized account information
        //--------------------------------------------------

        return [
            'id' => (int) $account['id'],
            'uuid' => $account['uuid'],
            'name' => $account['name'],
            'account_type' => $account['account_type'],
            'status' => $account['status'],
            'role' => $role,
        ];
    }

    //--------------------------------------------------
    // Require account owner permissions
    //--------------------------------------------------

    public static function requireOwner(
        PDO $pdo,
        int $userId,
        int $accountId,
        bool $forUpdate = false,
        ?string $sessionVersion = null
    ): array {
        $account = self::requireMember(
            $pdo,
            $userId,
            $accountId,
            $forUpdate,
            $sessionVersion
        );

        if ($account['role'] !== 'owner') {
            throw new DomainException(
                'Account access denied.'
            );
        }

        return $account;
    }
}
