<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland API Key Access Management
 *
 ************************************************************************/

require_once __DIR__ . '/AuditLog.php';
require_once __DIR__ . '/AccountAuthorization.php';
require_once __DIR__ . '/SubscriptionService.php';
require_once __DIR__ . '/OriginValidator.php';


final class ApiKeyAccessService
{

    /************************************************************************
     *
     * Retrieve allowed origins for an API key
     *
     ************************************************************************/

    public static function getOrigins(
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
        // Resolve API key within authorized account
        //--------------------------------------------------

        $key = self::getKey(
            $pdo,
            $accountId,
            $uuid
        );


        //--------------------------------------------------
        // Retrieve allowed origins
        //--------------------------------------------------

        return self::readOrigins(
            $pdo,
            (int) $key['id']
        );
    }

    /************************************************************************
     *
     * Add an allowed origin to an API key
     *
     ************************************************************************/

    public static function addOrigin(
        PDO $pdo,
        int $userId,
        int $accountId,
        string $sessionVersion,
        string $uuid,
        string $origin
    ): array {

        //--------------------------------------------------
        // Require an active transaction
        //--------------------------------------------------

        self::requireTransaction($pdo);


        //--------------------------------------------------
        // Validate and normalize input
        //--------------------------------------------------

        $uuid = self::validateUuid($uuid);

        $origin = OriginValidator::normalize($origin);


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
        // Resolve current API key
        //--------------------------------------------------

        $current = self::getKey(
            $pdo,
            $accountId,
            $uuid
        );

        self::requireMutableKey($current);

        $apiKeyId = (int) $current['id'];


        //--------------------------------------------------
        // Return unchanged origins for no-op requests
        //--------------------------------------------------

        $origins = self::readOrigins(
            $pdo,
            $apiKeyId
        );

        if (in_array($origin, $origins, true)) {

            return $origins;
        }


        //--------------------------------------------------
        // Authorize subscription before locking the key
        //--------------------------------------------------

        $subscription =
            SubscriptionService::requireApiAccess(
                $pdo,
                $accountId,
                true
            );


        //--------------------------------------------------
        // Lock API key record
        //--------------------------------------------------

        $key = self::getKey(
            $pdo,
            $accountId,
            $uuid,
            true
        );

        self::requireMutableKey($key);


        //--------------------------------------------------
        // Reject expansion of expired API keys
        //--------------------------------------------------

        if ((int) $key['is_expired'] === 1) {

            throw new DomainException(
                'Expired API keys cannot receive additional access rights.'
            );
        }


        //--------------------------------------------------
        // Retrieve current origins after locking
        //--------------------------------------------------

        $origins = self::readOrigins(
            $pdo,
            $apiKeyId
        );

        if (in_array($origin, $origins, true)) {

            return $origins;
        }


        //--------------------------------------------------
        // Enforce subscription origin quota
        //--------------------------------------------------

        if (
            count($origins)
            >= $subscription['max_origins_per_key']
        ) {

            throw new DomainException(
                'API key origin quota exceeded.'
            );
        }


        //--------------------------------------------------
        // Register allowed origin
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "INSERT INTO api_key_origins (
                api_key_id,
                origin
            ) VALUES (
                ?, ?
            )"
        );

        $statement->execute([
            $apiKeyId,
            $origin,
        ]);


        //--------------------------------------------------
        // Register access rights mutation
        //--------------------------------------------------

        self::registerAccessMutation(
            $pdo,
            $userId,
            $accountId,
            $key,
            'api_key.origin_added',
            [
                'origin' => $origin,
            ]
        );


        //--------------------------------------------------
        // Return updated origins
        //--------------------------------------------------

        return self::readOrigins(
            $pdo,
            $apiKeyId
        );
    }

    /************************************************************************
     *
     * Remove an allowed origin from an API key
     *
     ************************************************************************/

    public static function removeOrigin(
        PDO $pdo,
        int $userId,
        int $accountId,
        string $sessionVersion,
        string $uuid,
        string $origin
    ): array {

        //--------------------------------------------------
        // Require an active transaction
        //--------------------------------------------------

        self::requireTransaction($pdo);


        //--------------------------------------------------
        // Validate and normalize input
        //--------------------------------------------------

        $uuid = self::validateUuid($uuid);

        $origin = OriginValidator::normalize($origin);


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
        // Lock API key within authorized account
        //
        // Removing access rights does not require
        // an active subscription.
        //--------------------------------------------------

        $key = self::getKey(
            $pdo,
            $accountId,
            $uuid,
            true
        );

        self::requireMutableKey($key);

        $apiKeyId = (int) $key['id'];


        //--------------------------------------------------
        // Retrieve current origins
        //--------------------------------------------------

        $origins = self::readOrigins(
            $pdo,
            $apiKeyId
        );


        //--------------------------------------------------
        // Return unchanged origins for no-op requests
        //--------------------------------------------------

        if (!in_array($origin, $origins, true)) {

            return $origins;
        }


        //--------------------------------------------------
        // Remove allowed origin
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "DELETE FROM api_key_origins
             WHERE api_key_id = ?
               AND origin = ?"
        );

        $statement->execute([
            $apiKeyId,
            $origin,
        ]);

        if ($statement->rowCount() !== 1) {

            throw new RuntimeException(
                'API key origin removal failed.'
            );
        }


        //--------------------------------------------------
        // Register access rights mutation
        //--------------------------------------------------

        self::registerAccessMutation(
            $pdo,
            $userId,
            $accountId,
            $key,
            'api_key.origin_removed',
            [
                'origin' => $origin,
            ]
        );


        //--------------------------------------------------
        // Return updated origins
        //--------------------------------------------------

        return self::readOrigins(
            $pdo,
            $apiKeyId
        );
    }

    /************************************************************************
     *
     * Retrieve assigned datasets for an API key
     *
     ************************************************************************/

    public static function getDatasets(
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
        // Resolve API key within authorized account
        //--------------------------------------------------

        $key = self::getKey(
            $pdo,
            $accountId,
            $uuid
        );


        //--------------------------------------------------
        // Retrieve assigned datasets
        //--------------------------------------------------

        return self::readDatasets(
            $pdo,
            (int) $key['id']
        );
    }

    /************************************************************************
     *
     * Grant access to a dataset for an API key
     *
     ************************************************************************/

    public static function addDataset(
        PDO $pdo,
        int $userId,
        int $accountId,
        string $sessionVersion,
        string $uuid,
        string $datasetCode
    ): array {

        //--------------------------------------------------
        // Require an active transaction
        //--------------------------------------------------

        self::requireTransaction($pdo);


        //--------------------------------------------------
        // Validate input
        //--------------------------------------------------

        $uuid = self::validateUuid($uuid);

        $datasetCode = self::validateDatasetCode(
            $datasetCode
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
        // Resolve current API key
        //--------------------------------------------------

        $current = self::getKey(
            $pdo,
            $accountId,
            $uuid
        );

        self::requireMutableKey($current);

        $apiKeyId = (int) $current['id'];


        //--------------------------------------------------
        // Return unchanged datasets for no-op requests
        //--------------------------------------------------

        $datasets = self::readDatasets(
            $pdo,
            $apiKeyId
        );

        if (in_array($datasetCode, $datasets, true)) {

            return $datasets;
        }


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
        // Resolve available datasets for the subscription
        //
        // Only active datasets with a published current
        // version may receive new access assignments.
        //--------------------------------------------------

        $availableDatasets =
            SubscriptionService::getAvailableDatasets(
                $pdo,
                $subscription['plan_id'],
                true
            );


        //--------------------------------------------------
        // Resolve requested dataset
        //--------------------------------------------------

        $datasetId = null;

        foreach ($availableDatasets as $dataset) {

            if ($dataset['code'] === $datasetCode) {

                $datasetId = (int) $dataset['id'];

                break;
            }
        }

        if ($datasetId === null) {

            throw new DomainException(
                'Dataset access denied.'
            );
        }


        //--------------------------------------------------
        // Lock API key record
        //--------------------------------------------------

        $key = self::getKey(
            $pdo,
            $accountId,
            $uuid,
            true
        );

        self::requireMutableKey($key);


        //--------------------------------------------------
        // Reject expansion of expired API keys
        //--------------------------------------------------

        if ((int) $key['is_expired'] === 1) {

            throw new DomainException(
                'Expired API keys cannot receive additional access rights.'
            );
        }


        //--------------------------------------------------
        // Retrieve current datasets after locking
        //--------------------------------------------------

        $datasets = self::readDatasets(
            $pdo,
            $apiKeyId
        );

        if (in_array($datasetCode, $datasets, true)) {

            return $datasets;
        }


        //--------------------------------------------------
        // Register dataset access
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "INSERT INTO api_key_datasets (
                api_key_id,
                dataset_id
            ) VALUES (
                ?, ?
            )"
        );

        $statement->execute([
            $apiKeyId,
            $datasetId,
        ]);


        //--------------------------------------------------
        // Register access rights mutation
        //--------------------------------------------------

        self::registerAccessMutation(
            $pdo,
            $userId,
            $accountId,
            $key,
            'api_key.dataset_added',
            [
                'dataset_code' => $datasetCode,
            ]
        );


        //--------------------------------------------------
        // Return updated dataset assignments
        //--------------------------------------------------

        return self::readDatasets(
            $pdo,
            $apiKeyId
        );
    }

    /************************************************************************
     *
     * Remove access to a dataset for an API key
     *
     ************************************************************************/

    public static function removeDataset(
        PDO $pdo,
        int $userId,
        int $accountId,
        string $sessionVersion,
        string $uuid,
        string $datasetCode
    ): array {

        //--------------------------------------------------
        // Require an active transaction
        //--------------------------------------------------

        self::requireTransaction($pdo);


        //--------------------------------------------------
        // Validate input
        //--------------------------------------------------

        $uuid = self::validateUuid($uuid);

        $datasetCode = self::validateDatasetCode(
            $datasetCode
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
        // Lock API key within authorized account
        //
        // Removing access rights does not require
        // an active subscription.
        //--------------------------------------------------

        $key = self::getKey(
            $pdo,
            $accountId,
            $uuid,
            true
        );

        self::requireMutableKey($key);

        $apiKeyId = (int) $key['id'];


        //--------------------------------------------------
        // Retrieve current dataset assignments
        //--------------------------------------------------

        $datasets = self::readDatasets(
            $pdo,
            $apiKeyId
        );


        //--------------------------------------------------
        // Return unchanged datasets for no-op requests
        //--------------------------------------------------

        if (!in_array($datasetCode, $datasets, true)) {

            return $datasets;
        }


        //--------------------------------------------------
        // Remove dataset assignment
        //
        // Do not filter by dataset status, publication
        // status or subscription entitlement.
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "DELETE akd

             FROM api_key_datasets akd

             JOIN datasets d
                ON d.id = akd.dataset_id

             WHERE akd.api_key_id = ?
               AND d.code = ?"
        );

        $statement->execute([
            $apiKeyId,
            $datasetCode,
        ]);

        if ($statement->rowCount() !== 1) {

            throw new RuntimeException(
                'API key dataset removal failed.'
            );
        }


        //--------------------------------------------------
        // Register access rights mutation
        //--------------------------------------------------

        self::registerAccessMutation(
            $pdo,
            $userId,
            $accountId,
            $key,
            'api_key.dataset_removed',
            [
                'dataset_code' => $datasetCode,
            ]
        );


        //--------------------------------------------------
        // Return updated dataset assignments
        //--------------------------------------------------

        return self::readDatasets(
            $pdo,
            $apiKeyId
        );
    }

    /************************************************************************
     *
     * Resolve API key within an authorized account
     *
     * Internal use only after account authorization.
     *
     ************************************************************************/

    private static function getKey(
        PDO $pdo,
        int $accountId,
        string $uuid,
        bool $forUpdate = false
    ): array {

        if ($forUpdate) {

            self::requireTransaction($pdo);
        }


        //--------------------------------------------------
        // Retrieve internal API key metadata
        //--------------------------------------------------

        $sql = "
            SELECT
                id,
                uuid,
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
        ";

        if ($forUpdate) {

            $sql .= ' FOR UPDATE';
        }

        $statement = $pdo->prepare($sql);

        $statement->execute([
            $accountId,
            $uuid,
        ]);

        $key = $statement->fetch(PDO::FETCH_ASSOC);


        //--------------------------------------------------
        // Reject missing or inaccessible API key
        //--------------------------------------------------

        if ($key === false) {

            throw new DomainException(
                'API key not found.'
            );
        }

        return $key;
    }


    /************************************************************************
     *
     * Retrieve canonical origins by internal API key ID
     *
     ************************************************************************/

    private static function readOrigins(
        PDO $pdo,
        int $apiKeyId
    ): array {

        $statement = $pdo->prepare(
            "SELECT origin
             FROM api_key_origins
             WHERE api_key_id = ?
             ORDER BY origin"
        );

        $statement->execute([$apiKeyId]);

        return $statement->fetchAll(
            PDO::FETCH_COLUMN
        );
    }

    /************************************************************************
     *
     * Retrieve assigned datasets by internal API key ID
     *
     ************************************************************************/

    private static function readDatasets(
        PDO $pdo,
        int $apiKeyId
    ): array {

        $statement = $pdo->prepare(
            "SELECT
                d.code

             FROM api_key_datasets akd

             JOIN datasets d
                ON d.id = akd.dataset_id

             WHERE akd.api_key_id = ?

             ORDER BY d.code"
        );

        $statement->execute([$apiKeyId]);

        return $statement->fetchAll(
            PDO::FETCH_COLUMN
        );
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
                'API key access mutation requires an active transaction.'
            );
        }
    }

    /************************************************************************
     *
     * Reject modifications to revoked API keys
     *
     ************************************************************************/

    private static function requireMutableKey(
        array $key
    ): void {

        if ($key['status'] === 'revoked') {

            throw new DomainException(
                'Revoked API keys cannot be modified.'
            );
        }
    }

    /************************************************************************
     *
     * Register API key access rights mutation
     *
     * The account and API key must already be locked.
     * All operations must use the same transaction.
     *
     ************************************************************************/

    private static function registerAccessMutation(
        PDO $pdo,
        int $userId,
        int $accountId,
        array $key,
        string $eventType,
        array $metadata
    ): void {

        self::requireTransaction($pdo);


        //--------------------------------------------------
        // Resolve API key and synchronization version
        //--------------------------------------------------

        $apiKeyId = (int) $key['id'];

        $syncVersion =
            (int) $key['sync_version'] + 1;


        //--------------------------------------------------
        // Update synchronization version
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "UPDATE api_keys
             SET sync_version = ?
             WHERE id = ?
               AND account_id = ?"
        );

        $statement->execute([
            $syncVersion,
            $apiKeyId,
            $accountId,
        ]);

        if ($statement->rowCount() !== 1) {

            throw new RuntimeException(
                'API key synchronization version update failed.'
            );
        }


        //--------------------------------------------------
        // Register synchronization request
        //--------------------------------------------------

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


        //--------------------------------------------------
        // Extend audit metadata
        //--------------------------------------------------

        $metadata['account_id'] = $accountId;

        $metadata['sync_version'] = $syncVersion;


        //--------------------------------------------------
        // Register audit event
        //--------------------------------------------------

        AuditLog::write(
            $eventType,
            $userId,
            'api_key',
            $key['uuid'],
            $metadata,
            $pdo
        );
    }

    /************************************************************************
     *
     * Validate public dataset code
     *
     ************************************************************************/

    private static function validateDatasetCode(
        string $datasetCode
    ): string {

        $datasetCode = strtolower(trim($datasetCode));

        if (!preg_match(
            '/\A[a-z0-9][a-z0-9_-]{0,99}\z/',
            $datasetCode
        )) {

            throw new InvalidArgumentException(
                'Invalid dataset code.'
            );
        }

        return $datasetCode;
    }

}