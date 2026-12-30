<?php

declare(strict_types=1);

final class SubscriptionService
{
    //--------------------------------------------------
    // Retrieve account subscription and plan details
    //--------------------------------------------------

    public static function getSubscription(
        PDO $pdo,
        int $accountId,
        bool $forUpdate = false
    ): ?array {
        if ($accountId <= 0) {
            throw new InvalidArgumentException(
                'Invalid account ID.'
            );
        }

        if ($forUpdate && !$pdo->inTransaction()) {
            throw new LogicException(
                'An active transaction is required.'
            );
        }

        //--------------------------------------------------
        // Lock account and subscription before reading plan
        //--------------------------------------------------

        if ($forUpdate) {

            $statement = $pdo->prepare("
                SELECT id
                FROM accounts
                WHERE id = ?
                FOR UPDATE
            ");

            $statement->execute([$accountId]);

            if ($statement->fetchColumn() === false) {
                return null;
            }

            $statement = $pdo->prepare("
                SELECT id
                FROM account_subscriptions
                WHERE account_id = ?
                FOR UPDATE
            ");

            $statement->execute([$accountId]);

            if ($statement->fetchColumn() === false) {
                return null;
            }
        }

        $sql = "
            SELECT
                a.id AS account_id,
                a.account_type,
                a.status AS account_status,

                s.id AS subscription_id,
                s.status AS subscription_status,
                s.current_period_start,
                s.current_period_end,
                s.cancel_at_period_end,

                p.id AS plan_id,
                p.code AS plan_code,
                p.active AS plan_active,
                p.api_access_enabled,
                p.max_api_keys,
                p.max_origins_per_key,

                CASE
                    WHEN s.current_period_start IS NOT NULL
                     AND s.current_period_end IS NOT NULL
                     AND s.current_period_start <= UTC_TIMESTAMP()
                     AND s.current_period_end > UTC_TIMESTAMP()
                    THEN 1
                    ELSE 0
                END AS period_valid

            FROM accounts a

            JOIN account_subscriptions s
                ON s.account_id = a.id

            JOIN subscription_plans p
                ON p.id = s.subscription_plan_id

            WHERE a.id = ?
        ";

        if ($forUpdate) {
            $sql .= ' LOCK IN SHARE MODE';
        }

        $statement = $pdo->prepare($sql);
        $statement->execute([$accountId]);

        $subscription = $statement->fetch(PDO::FETCH_ASSOC);

        if (!$subscription) {
            return null;
        }

        //--------------------------------------------------
        // Normalize database result types
        //--------------------------------------------------

        foreach ([
            'account_id',
            'subscription_id',
            'plan_id',
            'max_api_keys',
            'max_origins_per_key',
        ] as $field) {
            $subscription[$field] =
                (int) $subscription[$field];
        }

        foreach ([
            'plan_active',
            'api_access_enabled',
            'cancel_at_period_end',
            'period_valid',
        ] as $field) {
            $subscription[$field] =
                (int) $subscription[$field] === 1;
        }

        return $subscription;
    }

    //--------------------------------------------------
    // Validate effective API access
    //--------------------------------------------------


    //--------------------------------------------------
    // Validate effective API access
    //--------------------------------------------------

    public static function requireApiAccess(
        PDO $pdo,
        int $accountId,
        bool $forUpdate = false
    ): array {

        if ($accountId <= 0) {
            throw new InvalidArgumentException(
                'Invalid account ID.'
            );
        }

        if ($forUpdate && !$pdo->inTransaction()) {
            throw new LogicException(
                'An active transaction is required.'
            );
        }

        //--------------------------------------------------
        // Lock personal owner before account records
        //--------------------------------------------------

        $lockedOwnerId = null;

        if ($forUpdate) {
            $lockedOwnerId = self::lockPersonalOwner(
                $pdo,
                $accountId
            );
        }

        //--------------------------------------------------
        // Retrieve and validate subscription
        //--------------------------------------------------

        $subscription = self::getSubscription(
            $pdo,
            $accountId,
            $forUpdate
        );

        if (
            $subscription === null
            || $subscription['account_status'] !== 'active'
            || !$subscription['plan_active']
            || !$subscription['api_access_enabled']
            || !$subscription['period_valid']
            || !in_array(
                $subscription['subscription_status'],
                ['active', 'trialing', 'past_due'],
                true
            )
        ) {
            throw new DomainException(
                'API access denied.'
            );
        }

        //--------------------------------------------------
        // Revalidate personal account ownership
        //--------------------------------------------------

        if ($subscription['account_type'] === 'personal') {

            if ($forUpdate) {

                $statement = $pdo->prepare("
                    SELECT user_id
                    FROM account_members
                    WHERE account_id = ?
                      AND role = 'owner'
                    FOR UPDATE
                ");

                $statement->execute([$accountId]);

                $owners = $statement->fetchAll(
                    PDO::FETCH_COLUMN
                );

                if (
                    $lockedOwnerId === null
                    || count($owners) !== 1
                    || (int) $owners[0] !== $lockedOwnerId
                ) {
                    throw new DomainException(
                        'API access denied.'
                    );
                }

            } elseif (!self::hasEligiblePersonalOwner(
                $pdo,
                $accountId,
                false
            )) {
                throw new DomainException(
                    'API access denied.'
                );
            }

        } elseif ($forUpdate && $lockedOwnerId !== null) {

            throw new DomainException(
                'API access denied.'
            );
        }

        return $subscription;
    }

    //--------------------------------------------------
    // Lock personal account owner before account locking
    //--------------------------------------------------

    private static function lockPersonalOwner(
        PDO $pdo,
        int $accountId
    ): ?int {

        //--------------------------------------------------
        // Resolve account type without acquiring locks
        //--------------------------------------------------

        $statement = $pdo->prepare("
            SELECT account_type
            FROM accounts
            WHERE id = ?
        ");

        $statement->execute([$accountId]);

        $accountType = $statement->fetchColumn();

        if ($accountType === false) {
            throw new DomainException(
                'API access denied.'
            );
        }

        if ($accountType !== 'personal') {
            return null;
        }

        //--------------------------------------------------
        // Resolve the current personal account owner
        //--------------------------------------------------

        $statement = $pdo->prepare("
            SELECT user_id
            FROM account_members
            WHERE account_id = ?
              AND role = 'owner'
        ");

        $statement->execute([$accountId]);

        $owners = $statement->fetchAll(PDO::FETCH_COLUMN);

        if (count($owners) !== 1) {
            throw new DomainException(
                'API access denied.'
            );
        }

        $ownerId = (int) $owners[0];

        //--------------------------------------------------
        // Lock and validate the owner
        //--------------------------------------------------

        $statement = $pdo->prepare("
            SELECT
                id,
                status,
                email_verified_at
            FROM users
            WHERE id = ?
            FOR UPDATE
        ");

        $statement->execute([$ownerId]);

        $owner = $statement->fetch(PDO::FETCH_ASSOC);

        if (
            !$owner
            || $owner['status'] !== 'active'
            || $owner['email_verified_at'] === null
        ) {
            throw new DomainException(
                'API access denied.'
            );
        }

        return $ownerId;
    }


    //--------------------------------------------------
    // Validate personal account owner eligibility
    //--------------------------------------------------

    private static function hasEligiblePersonalOwner(
        PDO $pdo,
        int $accountId,
        bool $forUpdate
    ): bool {
        $sql = "
            SELECT
                u.status,
                u.email_verified_at

            FROM account_members m

            JOIN users u
                ON u.id = m.user_id

            WHERE m.account_id = ?
              AND m.role = 'owner'
        ";

        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $statement = $pdo->prepare($sql);
        $statement->execute([$accountId]);

        $owners = $statement->fetchAll(PDO::FETCH_ASSOC);

        //--------------------------------------------------
        // A personal account must have exactly one owner
        //--------------------------------------------------

        return count($owners) === 1
            && $owners[0]['status'] === 'active'
            && $owners[0]['email_verified_at'] !== null;
    }

    //--------------------------------------------------
    // Retrieve dataset entitlements for a plan
    //--------------------------------------------------

    public static function getEntitledDatasets(
        PDO $pdo,
        int $planId,
        bool $forUpdate = false
    ): array {
        if ($planId <= 0) {
            throw new InvalidArgumentException(
                'Invalid subscription plan ID.'
            );
        }

        if ($forUpdate && !$pdo->inTransaction()) {
            throw new LogicException(
                'An active transaction is required.'
            );
        }

        $sql = "
            SELECT
                d.id,
                d.uuid,
                d.code,
                d.status

            FROM subscription_plan_datasets spd

            JOIN datasets d
                ON d.id = spd.dataset_id

            WHERE spd.subscription_plan_id = ?

            ORDER BY
                d.sort_order,
                d.code
        ";

        if ($forUpdate) {
            $sql .= ' LOCK IN SHARE MODE';
        }

        $statement = $pdo->prepare($sql);
        $statement->execute([$planId]);

        $datasets = $statement->fetchAll(PDO::FETCH_ASSOC);

        foreach ($datasets as &$dataset) {
            $dataset['id'] = (int) $dataset['id'];
        }

        unset($dataset);

        return $datasets;
    }

    //--------------------------------------------------
    // Retrieve available datasets for a plan
    //--------------------------------------------------

    public static function getAvailableDatasets(
        PDO $pdo,
        int $planId,
        bool $forUpdate = false
    ): array {
        if ($planId <= 0) {
            throw new InvalidArgumentException(
                'Invalid subscription plan ID.'
            );
        }

        if ($forUpdate && !$pdo->inTransaction()) {
            throw new LogicException(
                'An active transaction is required.'
            );
        }

        $sql = "
            SELECT
                d.id,
                d.uuid,
                d.code,
                d.status,

                dv.id AS version_id,
                dv.version,
                dv.storage_prefix,
                dv.entrypoint

            FROM subscription_plan_datasets spd

            JOIN datasets d
                ON d.id = spd.dataset_id

            JOIN dataset_versions dv
                ON dv.dataset_id = d.id
               AND dv.id = d.current_version_id

            WHERE spd.subscription_plan_id = ?
              AND d.status = 'active'
              AND dv.status = 'published'

            ORDER BY
                d.sort_order,
                d.code
        ";

        if ($forUpdate) {
            $sql .= ' LOCK IN SHARE MODE';
        }

        $statement = $pdo->prepare($sql);
        $statement->execute([$planId]);

        $datasets = $statement->fetchAll(PDO::FETCH_ASSOC);

        foreach ($datasets as &$dataset) {
            $dataset['id'] = (int) $dataset['id'];
            $dataset['version_id'] =
                (int) $dataset['version_id'];
        }

        unset($dataset);

        return $datasets;
    }
}