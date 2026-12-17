<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland API Key Management
 *
 ************************************************************************/

require_once __DIR__ . '/Uuid.php';
require_once __DIR__ . '/AuditLog.php';
require_once __DIR__ . '/ApiKeyGenerator.php';
require_once __DIR__ . '/AccountAuthorization.php';
require_once __DIR__ . '/SubscriptionService.php';


final class ApiKeyService
{

    /************************************************************************
     *
     * Create a new API key
     *
     ************************************************************************/

    public static function create(
        PDO $pdo,
        int $userId,
        int $accountId,
        string $sessionVersion,
        string $name,
        ?string $description = null,
        ?string $expiresAt = null
    ): array {

        //--------------------------------------------------
        // Require an active transaction
        //--------------------------------------------------

        self::requireTransaction($pdo);


        //--------------------------------------------------
        // Validate input
        //--------------------------------------------------

        $name = self::validateName($name);

        $description = self::validateDescription(
            $description
        );

        $expiresAt = self::validateExpiresAt(
            $expiresAt
        );


        //--------------------------------------------------
        // Authorize account owner
        //--------------------------------------------------

        AccountAuthorization::requireOwner(
            $pdo,
            $userId,
            $accountId,
            true,
            $sessionVersion
        );


        //--------------------------------------------------
        // Authorize subscription
        //--------------------------------------------------

        $subscription =
            SubscriptionService::requireApiAccess(
                $pdo,
                $accountId,
                true
            );


        //--------------------------------------------------
        // Enforce account API key quota
        //--------------------------------------------------

        self::requireAvailableKeySlot(
            $pdo,
            $accountId,
            $subscription['max_api_keys']
        );


        //--------------------------------------------------
        // Generate API key and public UUID
        //--------------------------------------------------

        $generated = ApiKeyGenerator::generate();

        $uuid = Uuid::v4();


        //--------------------------------------------------
        // Store API key hash and metadata
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "INSERT INTO api_keys (
                uuid,
                account_id,
                created_by_user_id,
                name,
                description,
                key_hash,
                key_prefix,
                status,
                expires_at,
                sync_version,
                synced_version
            ) VALUES (
                :uuid,
                :account_id,
                :created_by_user_id,
                :name,
                :description,
                :key_hash,
                :key_prefix,
                'active',
                :expires_at,
                1,
                0
            )"
        );

        $statement->execute([
            'uuid' => $uuid,
            'account_id' => $accountId,
            'created_by_user_id' => $userId,
            'name' => $name,
            'description' => $description,
            'key_hash' => $generated['key_hash'],
            'key_prefix' => $generated['key_prefix'],
            'expires_at' => $expiresAt,
        ]);

        $apiKeyId = (int) $pdo->lastInsertId();


        //--------------------------------------------------
        // Register initial synchronization request
        //--------------------------------------------------

        self::enqueueSynchronization(
            $pdo,
            $apiKeyId,
            1
        );


        //--------------------------------------------------
        // Register audit event
        //--------------------------------------------------

        AuditLog::write(
            'api_key.created',
            $userId,
            'api_key',
            $uuid,
            [
                'account_id' => $accountId,
                'sync_version' => 1,
            ],
            $pdo
        );


        //--------------------------------------------------
        // Return key and safe metadata
        //
        // The caller must commit before exposing the
        // original API key to the client.
        //--------------------------------------------------

        return [
            'uuid' => $uuid,
            'key' => $generated['key'],
            'key_prefix' => $generated['key_prefix'],
            'name' => $name,
            'description' => $description,
            'status' => 'active',
            'expires_at' => $expiresAt,
            'sync_version' => 1,
            'synced_version' => 0,
            'last_synced_at' => null,
        ];
    }


    /************************************************************************
     *
     * Get all API keys for an account
     *
     ************************************************************************/

    public static function getAll(
        PDO $pdo,
        int $userId,
        int $accountId,
        string $sessionVersion
    ): array {

        //--------------------------------------------------
        // Authorize account membership
        //--------------------------------------------------

        AccountAuthorization::requireMember(
            $pdo,
            $userId,
            $accountId,
            false,
            $sessionVersion
        );


        //--------------------------------------------------
        // Retrieve safe API key metadata
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "SELECT
                uuid,
                name,
                description,
                key_prefix,
                status,
                expires_at,
                revoked_at,
                created_at,
                updated_at,
                sync_version,
                synced_version,
                last_synced_at
             FROM api_keys
             WHERE account_id = ?
             ORDER BY created_at DESC, id DESC"
        );

        $statement->execute([$accountId]);


        //--------------------------------------------------
        // Normalize response data
        //--------------------------------------------------

        $keys = [];

        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {

            $keys[] = self::normalizeMetadata($row);
        }

        return $keys;
    }


    /************************************************************************
     *
     * Get a specific API key by UUID
     *
     ************************************************************************/

    public static function getByUuid(
        PDO $pdo,
        int $userId,
        int $accountId,
        string $sessionVersion,
        string $uuid
    ): array {

        //--------------------------------------------------
        // Validate public API key identifier
        //--------------------------------------------------

        $uuid = self::validateUuid($uuid);


        //--------------------------------------------------
        // Authorize account membership
        //--------------------------------------------------

        AccountAuthorization::requireMember(
            $pdo,
            $userId,
            $accountId,
            false,
            $sessionVersion
        );


        //--------------------------------------------------
        // Retrieve safe API key metadata
        //
        // Always restrict lookup to the authorized account.
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "SELECT
                uuid,
                name,
                description,
                key_prefix,
                status,
                expires_at,
                revoked_at,
                created_at,
                updated_at,
                sync_version,
                synced_version,
                last_synced_at
             FROM api_keys
             WHERE account_id = ?
               AND uuid = ?
             LIMIT 1"
        );

        $statement->execute([
            $accountId,
            $uuid,
        ]);

        $row = $statement->fetch(PDO::FETCH_ASSOC);


        //--------------------------------------------------
        // Reject missing or inaccessible API key
        //--------------------------------------------------

        if ($row === false) {

            throw new DomainException(
                'API key not found.'
            );
        }

        return self::normalizeMetadata($row);
    }


    /************************************************************************
     *
     * Update API key metadata
     *
     ************************************************************************/

    public static function update(
        PDO $pdo,
        int $userId,
        int $accountId,
        string $sessionVersion,
        string $uuid,
        string $name,
        ?string $description,
        ?string $expiresAt
    ): array {

        //--------------------------------------------------
        // Require an active transaction
        //--------------------------------------------------

        self::requireTransaction($pdo);


        //--------------------------------------------------
        // Validate input
        //--------------------------------------------------

        $uuid = self::validateUuid($uuid);

        $name = self::validateName($name);

        $description = self::validateDescription(
            $description
        );


        //--------------------------------------------------
        // Authorize account owner and lock account
        //--------------------------------------------------

        AccountAuthorization::requireOwner(
            $pdo,
            $userId,
            $accountId,
            true,
            $sessionVersion
        );


        //--------------------------------------------------
        // Retrieve current API key metadata
        //--------------------------------------------------

        $current = self::getByUuid(
            $pdo,
            $userId,
            $accountId,
            $sessionVersion,
            $uuid
        );


        //--------------------------------------------------
        // Reject revoked API keys
        //--------------------------------------------------

        if ($current['status'] === 'revoked') {

            throw new DomainException(
                'Revoked API keys cannot be modified.'
            );
        }


        //--------------------------------------------------
        // Detect expiration changes
        //
        // An unchanged expiration date may already be
        // in the past. Metadata updates remain allowed.
        //--------------------------------------------------

        $expirationChanged =
            $expiresAt !== $current['expires_at'];

        if ($expirationChanged) {

            $expiresAt = self::validateExpiresAt(
                $expiresAt
            );

            SubscriptionService::requireApiAccess(
                $pdo,
                $accountId,
                true
            );
        }


        //--------------------------------------------------
        // Detect actual metadata changes
        //--------------------------------------------------

        $changedFields = [];

        if ($name !== $current['name']) {

            $changedFields[] = 'name';
        }

        if ($description !== $current['description']) {

            $changedFields[] = 'description';
        }

        if ($expirationChanged) {

            $changedFields[] = 'expires_at';
        }


        //--------------------------------------------------
        // Return unchanged metadata for no-op updates
        //--------------------------------------------------

        if ($changedFields === []) {

            return $current;
        }


        //--------------------------------------------------
        // Lock API key record
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "SELECT
                id,
                status,
                sync_version
             FROM api_keys
             WHERE account_id = ?
               AND uuid = ?
             FOR UPDATE"
        );

        $statement->execute([
            $accountId,
            $uuid,
        ]);

        $lockedKey = $statement->fetch(PDO::FETCH_ASSOC);

        if ($lockedKey === false) {

            throw new DomainException(
                'API key not found.'
            );
        }

        if ($lockedKey['status'] === 'revoked') {

            throw new DomainException(
                'Revoked API keys cannot be modified.'
            );
        }

        $apiKeyId = (int) $lockedKey['id'];

        $syncVersion = (int) $lockedKey['sync_version'];


        //--------------------------------------------------
        // Increment synchronization version only when
        // effective access configuration changes
        //--------------------------------------------------

        if ($expirationChanged) {

            $syncVersion++;
        }


        //--------------------------------------------------
        // Update API key metadata
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "UPDATE api_keys
             SET
                name = :name,
                description = :description,
                expires_at = :expires_at,
                sync_version = :sync_version
             WHERE id = :id
               AND account_id = :account_id"
        );

        $statement->execute([
            'name' => $name,
            'description' => $description,
            'expires_at' => $expiresAt,
            'sync_version' => $syncVersion,
            'id' => $apiKeyId,
            'account_id' => $accountId,
        ]);


        //--------------------------------------------------
        // Register synchronization request
        //--------------------------------------------------

        if ($expirationChanged) {

            self::enqueueSynchronization(
                $pdo,
                $apiKeyId,
                $syncVersion
            );
        }


        //--------------------------------------------------
        // Register audit event
        //--------------------------------------------------

        AuditLog::write(
            'api_key.updated',
            $userId,
            'api_key',
            $uuid,
            [
                'account_id' => $accountId,
                'changed_fields' => $changedFields,
                'sync_version' => $syncVersion,
            ],
            $pdo
        );


        //--------------------------------------------------
        // Return updated safe metadata
        //--------------------------------------------------

        return self::getByUuid(
            $pdo,
            $userId,
            $accountId,
            $sessionVersion,
            $uuid
        );
    }


    /************************************************************************
     *
     * Deactivate API key
     *
     ************************************************************************/

    public static function deactivate(
        PDO $pdo,
        int $userId,
        int $accountId,
        string $sessionVersion,
        string $uuid
    ): array {

        return self::changeStatus(
            $pdo,
            $userId,
            $accountId,
            $sessionVersion,
            $uuid,
            'inactive'
        );
    }


    /************************************************************************
     *
     * Reactivate API key
     *
     ************************************************************************/

    public static function reactivate(
        PDO $pdo,
        int $userId,
        int $accountId,
        string $sessionVersion,
        string $uuid
    ): array {

        return self::changeStatus(
            $pdo,
            $userId,
            $accountId,
            $sessionVersion,
            $uuid,
            'active'
        );
    }


    /************************************************************************
     *
     * Change API key status
     *
     ************************************************************************/

    private static function changeStatus(
        PDO $pdo,
        int $userId,
        int $accountId,
        string $sessionVersion,
        string $uuid,
        string $targetStatus
    ): array {

        //--------------------------------------------------
        // Require an active transaction
        //--------------------------------------------------

        self::requireTransaction($pdo);


        //--------------------------------------------------
        // Validate input
        //--------------------------------------------------

        $uuid = self::validateUuid($uuid);

        if (!in_array(
            $targetStatus,
            ['active', 'inactive', 'revoked'],
            true
        )) {

            throw new InvalidArgumentException(
                'Invalid API key status.'
            );
        }


        //--------------------------------------------------
        // Authorize account owner and lock account
        //--------------------------------------------------

        AccountAuthorization::requireOwner(
            $pdo,
            $userId,
            $accountId,
            true,
            $sessionVersion
        );


        //--------------------------------------------------
        // Retrieve current API key metadata
        //--------------------------------------------------

        $current = self::getByUuid(
            $pdo,
            $userId,
            $accountId,
            $sessionVersion,
            $uuid
        );

        $currentStatus = $current['status'];


        //--------------------------------------------------
        // Return unchanged metadata for no-op requests
        //--------------------------------------------------

        if ($currentStatus === $targetStatus) {

            return $current;
        }


        //--------------------------------------------------
        // Revocation is permanent
        //--------------------------------------------------

        if ($currentStatus === 'revoked') {

            throw new DomainException(
                'Revoked API keys cannot be reactivated or deactivated.'
            );
        }


        //--------------------------------------------------
        // Reactivation requires valid API access
        //
        // Authorize subscription before locking the key
        //--------------------------------------------------

        if ($targetStatus === 'active') {

            SubscriptionService::requireApiAccess(
                $pdo,
                $accountId,
                true
            );
        }


        //--------------------------------------------------
        // Lock API key record
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "SELECT
                id,
                status,
                expires_at,
                sync_version,
                CASE
                    WHEN expires_at IS NOT NULL
                     AND expires_at <= UTC_TIMESTAMP()
                    THEN 1
                    ELSE 0
                END AS is_expired
             FROM api_keys
             WHERE account_id = ?
               AND uuid = ?
             FOR UPDATE"
        );

        $statement->execute([
            $accountId,
            $uuid,
        ]);

        $lockedKey = $statement->fetch(PDO::FETCH_ASSOC);

        if ($lockedKey === false) {

            throw new DomainException(
                'API key not found.'
            );
        }


        //--------------------------------------------------
        // Verify status after acquiring the lock
        //--------------------------------------------------

        if ($lockedKey['status'] !== $currentStatus) {

            throw new DomainException(
                'API key status changed. Retry the request.'
            );
        }


        //--------------------------------------------------
        // Reject reactivation of expired API keys
        //--------------------------------------------------

        if (
            $targetStatus === 'active'
            && (int) $lockedKey['is_expired'] === 1
        ) {

            throw new DomainException(
                'Expired API keys cannot be reactivated.'
            );
        }


        //--------------------------------------------------
        // Increment synchronization version
        //--------------------------------------------------

        $apiKeyId = (int) $lockedKey['id'];

        $syncVersion =
            (int) $lockedKey['sync_version'] + 1;


        //--------------------------------------------------
        // Update API key status
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "UPDATE api_keys
             SET
                status = :status,
                revoked_at = CASE
                    WHEN :is_revoked = 1
                    THEN UTC_TIMESTAMP()
                    ELSE NULL
                END,
                sync_version = :sync_version
             WHERE id = :id
               AND account_id = :account_id"
        );

        $statement->execute([
            'status' => $targetStatus,
            'is_revoked' => $targetStatus === 'revoked' ? 1 : 0,
            'sync_version' => $syncVersion,
            'id' => $apiKeyId,
            'account_id' => $accountId,
        ]);


        //--------------------------------------------------
        // Register synchronization request
        //--------------------------------------------------

        self::enqueueSynchronization(
            $pdo,
            $apiKeyId,
            $syncVersion
        );


        //--------------------------------------------------
        // Resolve audit event type
        //--------------------------------------------------

        $eventType = match ($targetStatus) {

            'active'   => 'api_key.reactivated',
            'inactive' => 'api_key.deactivated',
            'revoked'  => 'api_key.revoked',
        };


        //--------------------------------------------------
        // Register audit event
        //--------------------------------------------------

        AuditLog::write(
            $eventType,
            $userId,
            'api_key',
            $uuid,
            [
                'account_id' => $accountId,
                'previous_status' => $currentStatus,
                'new_status' => $targetStatus,
                'sync_version' => $syncVersion,
            ],
            $pdo
        );


        //--------------------------------------------------
        // Return updated safe metadata
        //--------------------------------------------------

        return self::getByUuid(
            $pdo,
            $userId,
            $accountId,
            $sessionVersion,
            $uuid
        );
    }

    /************************************************************************
     *
     * Permanently revoke API key
     *
     ************************************************************************/

    public static function revoke(
        PDO $pdo,
        int $userId,
        int $accountId,
        string $sessionVersion,
        string $uuid
    ): array {

        return self::changeStatus(
            $pdo,
            $userId,
            $accountId,
            $sessionVersion,
            $uuid,
            'revoked'
        );
    }


    /************************************************************************
     *
     * Normalize public API key metadata
     *
     ************************************************************************/

    private static function normalizeMetadata(
        array $row
    ): array {

        return [
            'uuid' => $row['uuid'],
            'name' => $row['name'],
            'description' => $row['description'],
            'key_prefix' => $row['key_prefix'],
            'status' => $row['status'],
            'expires_at' => $row['expires_at'],
            'revoked_at' => $row['revoked_at'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
            'sync_version' => (int) $row['sync_version'],
            'synced_version' => (int) $row['synced_version'],
            'last_synced_at' => $row['last_synced_at'],
        ];
    }


    /************************************************************************
     *
     * Validate public API key UUID
     *
     ************************************************************************/

    private static function validateUuid(
        string $uuid
    ): string {

        $uuid = strtolower(trim($uuid));

        if (!preg_match(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',
            $uuid
        )) {

            throw new InvalidArgumentException(
                'Invalid API key UUID.'
            );
        }

        return $uuid;
    }


    /************************************************************************
     *
     * Require an active database transaction
     *
     ************************************************************************/

    private static function requireTransaction(
        PDO $pdo
    ): void {

        if (!$pdo->inTransaction()) {

            throw new LogicException(
                'API key mutation requires an active transaction.'
            );
        }
    }


    /************************************************************************
     *
     * Validate API key name
     *
     ************************************************************************/

    private static function validateName(
        string $name
    ): string {

        $name = trim($name);

        if (
            $name === ''
            || !mb_check_encoding($name, 'UTF-8')
            || mb_strlen($name, 'UTF-8') > 150
            || preg_match('/[\x00-\x1F\x7F]/', $name)
        ) {

            throw new InvalidArgumentException(
                'Invalid API key name.'
            );
        }

        return $name;
    }


    /************************************************************************
     *
     * Validate optional API key description
     *
     ************************************************************************/

    private static function validateDescription(
        ?string $description
    ): ?string {

        if ($description === null) {
            return null;
        }

        $description = trim($description);

        if ($description === '') {
            return null;
        }

        if (
            !mb_check_encoding($description, 'UTF-8')
            || mb_strlen($description, 'UTF-8') > 500
            || preg_match(
                '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',
                $description
            )
        ) {

            throw new InvalidArgumentException(
                'Invalid API key description.'
            );
        }

        return $description;
    }


    /************************************************************************
     *
     * Validate optional expiration date in UTC
     *
     ************************************************************************/

    private static function validateExpiresAt(
        ?string $expiresAt
    ): ?string {

        if ($expiresAt === null) {
            return null;
        }

        if (!preg_match(
            '/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/',
            $expiresAt
        )) {

            throw new InvalidArgumentException(
                'Invalid API key expiration date.'
            );
        }

        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $expiresAt,
            new DateTimeZone('UTC')
        );

        if (
            $date === false
            || $date->format('Y-m-d H:i:s') !== $expiresAt
        ) {

            throw new InvalidArgumentException(
                'Invalid API key expiration date.'
            );
        }

        if ($date->getTimestamp() <= time()) {

            throw new InvalidArgumentException(
                'API key expiration date must be in the future.'
            );
        }

        return $date->format('Y-m-d H:i:s');
    }


    /************************************************************************
     *
     * Enforce account API key quota
     *
     ************************************************************************/

    private static function requireAvailableKeySlot(
        PDO $pdo,
        int $accountId,
        int $maxApiKeys
    ): void {

        //--------------------------------------------------
        // The account must already be locked by the
        // authorization services.
        //
        // Active and inactive keys count towards quota,
        // including expired keys. Revoked keys do not.
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "SELECT COUNT(*)
             FROM api_keys
             WHERE account_id = ?
               AND status IN ('active', 'inactive')"
        );

        $statement->execute([$accountId]);

        $keyCount = (int) $statement->fetchColumn();

        if ($keyCount >= $maxApiKeys) {

            throw new DomainException(
                'API key quota exceeded.'
            );
        }
    }


    /************************************************************************
     *
     * Register synchronization queue entry
     *
     ************************************************************************/

    private static function enqueueSynchronization(
        PDO $pdo,
        int $apiKeyId,
        int $syncVersion
    ): void {

        self::requireTransaction($pdo);

        $statement = $pdo->prepare(
            "INSERT INTO api_key_sync_queue (
                api_key_id,
                sync_version,
                status
            ) VALUES (
                ?, ?, 'pending'
            )"
        );

        $statement->execute([
            $apiKeyId,
            $syncVersion,
        ]);
    }
}
