<?php

declare(strict_types=1);


require_once __DIR__ . '/SubscriptionService.php';
require_once __DIR__ . '/OriginValidator.php';
require_once __DIR__ . '/CloudflareKvService.php';

final class ApiKeySyncService
{

    //--------------------------------------------------
    // Synchronization process lock
    //--------------------------------------------------

    private const SYNC_LOCK_NAME =
        '3dtilesnederland:local:api-key-sync';


    //--------------------------------------------------
    // Build effective API key configuration
    //--------------------------------------------------

    public static function buildEffectiveConfiguration(
        PDO $pdo,
        int $apiKeyId
    ): array {

        if ($apiKeyId <= 0) {
            throw new InvalidArgumentException(
                'Invalid API key ID.'
            );
        }

        if ($pdo->inTransaction()) {
            throw new LogicException(
                'An independent transaction is required.'
            );
        }

        //--------------------------------------------------
        // Start a consistent read-only transaction
        //--------------------------------------------------

        $pdo->exec(
            'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY'
        );

        $pdo->beginTransaction();

        try {

            //--------------------------------------------------
            // Retrieve API key
            //--------------------------------------------------

            $statement = $pdo->prepare("
                SELECT
                    id,
                    uuid,
                    account_id,
                    key_hash,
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
                WHERE id = ?
            ");

            $statement->execute([$apiKeyId]);

            $key = $statement->fetch(PDO::FETCH_ASSOC);

            if ($key === false) {
                throw new DomainException(
                    'API key not found.'
                );
            }

            $accountId = (int) $key['account_id'];

            //--------------------------------------------------
            // Initialize configuration with access denied
            //--------------------------------------------------

            $payload = [
                'account_id'       => $accountId,
                'api_key_id'       => $key['uuid'],
                'sync_version'     => (int) $key['sync_version'],
                'active'           => false,
                'allowed_origins'  => [],
                'allowed_datasets' => [],
                'expires_at'       => '2000-01-01T00:00:00Z'
            ];

            //--------------------------------------------------
            // Validate API key and subscription eligibility
            //--------------------------------------------------

            if (
                $key['status'] === 'active'
                && (int) $key['is_expired'] === 0
            ) {

                $subscription = null;

                try {

                    $subscription =
                        SubscriptionService::requireApiAccess(
                            $pdo,
                            $accountId
                        );

                } catch (DomainException $exception) {

                    // Access denied by subscription rules.
                    // Database and unexpected errors propagate.

                }

                //--------------------------------------------------
                // Build effective access rights
                //--------------------------------------------------

                if ($subscription !== null) {

                    $expiresAt =
                        $subscription['current_period_end'];

                    if (
                        $key['expires_at'] !== null
                        && $key['expires_at'] < $expiresAt
                    ) {
                        $expiresAt = $key['expires_at'];
                    }

                    $payload['allowed_origins'] =
                        self::readEffectiveOrigins(
                            $pdo,
                            $apiKeyId
                        );

                    $payload['allowed_datasets'] =
                        self::readEffectiveDatasets(
                            $pdo,
                            $apiKeyId,
                            $subscription['plan_id']
                        );

                    $payload['expires_at'] =
                        self::formatExpiration($expiresAt);

                    $payload['active'] = true;
                }
            }

            //--------------------------------------------------
            // Validate stored key hash
            //--------------------------------------------------

            if (
                preg_match(
                    '/\A[a-f0-9]{64}\z/',
                    $key['key_hash']
                ) !== 1
            ) {
                throw new RuntimeException(
                    'Invalid stored API key hash.'
                );
            }

            //--------------------------------------------------
            // Complete read-only transaction
            //--------------------------------------------------

            $pdo->commit();

            return [
                'key_hash' => $key['key_hash'],
                'payload'  => $payload
            ];

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }
    }

    //--------------------------------------------------
    // Synchronize effective API key configuration
    //--------------------------------------------------

    public static function synchronizeKey(
        PDO $pdo,
        CloudflareKvService $kvService,
        int $apiKeyId
    ): array {

        //--------------------------------------------------
        // Validate execution environment
        //--------------------------------------------------

        self::requireSyncEnvironment($pdo);

        //--------------------------------------------------
        // Build current effective configuration
        //--------------------------------------------------

        $configuration =
            self::buildEffectiveConfiguration(
                $pdo,
                $apiKeyId
            );

        $keyHash = $configuration['key_hash'];
        $payload = $configuration['payload'];

        //--------------------------------------------------
        // Write effective configuration to Cloudflare KV
        //--------------------------------------------------

        $kvService->put(
            $keyHash,
            $payload
        );

        //--------------------------------------------------
        // Return synchronization result
        //--------------------------------------------------

        return [
            'api_key_id'   => $payload['api_key_id'],
            'sync_version' => $payload['sync_version'],
            'active'       => $payload['active']
        ];
    }

    //--------------------------------------------------
    // Acquire exclusive synchronization lock
    //--------------------------------------------------

    public static function acquireSyncLock(
        PDO $pdo
    ): bool {

        self::requireSyncEnvironment($pdo);

        //--------------------------------------------------
        // Prevent recursive lock acquisition
        //--------------------------------------------------

        if (self::ownsSyncLock($pdo)) {
            throw new LogicException(
                'Synchronization lock already owned.'
            );
        }

        //--------------------------------------------------
        // Attempt immediate lock acquisition
        //--------------------------------------------------

        $statement = $pdo->prepare("
            SELECT GET_LOCK(?, 0)
        ");

        $statement->execute([
            self::SYNC_LOCK_NAME
        ]);

        $result = $statement->fetchColumn();

        if ($result === 1 || $result === '1') {
            return true;
        }

        if ($result === 0 || $result === '0') {
            return false;
        }

        throw new RuntimeException(
            'Unable to acquire synchronization lock.'
        );
    }

    //--------------------------------------------------
    // Check synchronization lock ownership
    //--------------------------------------------------

    public static function ownsSyncLock(
        PDO $pdo
    ): bool {

        self::requireSyncEnvironment($pdo);

        $statement = $pdo->prepare("
            SELECT CASE
                WHEN IS_USED_LOCK(?) = CONNECTION_ID()
                THEN 1
                ELSE 0
            END
        ");

        $statement->execute([
            self::SYNC_LOCK_NAME
        ]);

        $result = $statement->fetchColumn();

        if ($result === 1 || $result === '1') {
            return true;
        }

        if ($result === 0 || $result === '0') {
            return false;
        }

        throw new RuntimeException(
            'Unable to verify synchronization lock.'
        );
    }

    //--------------------------------------------------
    // Release exclusive synchronization lock
    //--------------------------------------------------

    public static function releaseSyncLock(
        PDO $pdo
    ): void {

        self::requireSyncEnvironment($pdo);

        $statement = $pdo->prepare("
            SELECT RELEASE_LOCK(?)
        ");

        $statement->execute([
            self::SYNC_LOCK_NAME
        ]);

        $result = $statement->fetchColumn();

        if ($result !== 1 && $result !== '1') {
            throw new RuntimeException(
                'Unable to release synchronization lock.'
            );
        }
    }

    //--------------------------------------------------
    // Claim next available synchronization job
    //--------------------------------------------------

    public static function claimNextJob(
        PDO $pdo,
        string $workerId
    ): ?array {

        self::requireSyncEnvironment($pdo);

        //--------------------------------------------------
        // Validate worker identification
        //--------------------------------------------------

        if (
            preg_match(
                '/\A[a-zA-Z0-9._:-]{1,100}\z/',
                $workerId
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid synchronization worker ID.'
            );
        }

        //--------------------------------------------------
        // Require exclusive synchronization lock
        //--------------------------------------------------

        if (!self::ownsSyncLock($pdo)) {
            throw new LogicException(
                'Synchronization lock is required.'
            );
        }

        //--------------------------------------------------
        // Require independent transaction
        //--------------------------------------------------

        if ($pdo->inTransaction()) {
            throw new LogicException(
                'An independent transaction is required.'
            );
        }

        //--------------------------------------------------
        // Start claim transaction
        //--------------------------------------------------

        $pdo->exec(
            'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'
        );

        $pdo->beginTransaction();

        try {

            //--------------------------------------------------
            // Select next available synchronization job
            //--------------------------------------------------

            $statement = $pdo->prepare("
                SELECT
                    id,
                    api_key_id,
                    sync_version,
                    attempts
                FROM api_key_sync_queue
                WHERE status = 'pending'
                  AND next_attempt_at <= UTC_TIMESTAMP()
                ORDER BY
                    next_attempt_at,
                    id
                LIMIT 1
                FOR UPDATE
            ");

            $statement->execute();

            $job = $statement->fetch(PDO::FETCH_ASSOC);

            //--------------------------------------------------
            // No available synchronization job
            //--------------------------------------------------

            if ($job === false) {

                $pdo->commit();

                return null;
            }

            //--------------------------------------------------
            // Claim selected synchronization job
            //--------------------------------------------------

            $statement = $pdo->prepare("
                UPDATE api_key_sync_queue
                SET
                    status = 'processing',
                    attempts = attempts + 1,
                    locked_at = UTC_TIMESTAMP(),
                    locked_by = ?
                WHERE id = ?
                  AND status = 'pending'
            ");

            $statement->execute([
                $workerId,
                $job['id']
            ]);

            if ($statement->rowCount() !== 1) {
                throw new RuntimeException(
                    'Synchronization job claim failed.'
                );
            }

            //--------------------------------------------------
            // Complete claim transaction
            //--------------------------------------------------

            $pdo->commit();

            //--------------------------------------------------
            // Return claimed synchronization job
            //--------------------------------------------------

            return [
                'id'           => (int) $job['id'],
                'api_key_id'   => (int) $job['api_key_id'],
                'sync_version' => (int) $job['sync_version'],
                'attempts'     => (int) $job['attempts'] + 1,
                'status'       => 'processing',
                'locked_by'    => $workerId
            ];

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }
    }


    //--------------------------------------------------
    // Inspect claimed synchronization job
    //--------------------------------------------------

    public static function inspectClaimedJob(
        PDO $pdo,
        int $jobId,
        string $workerId
    ): array {

        self::validateClaimedJobRequest($pdo, $jobId, $workerId);

        //--------------------------------------------------
        // Start consistent read-only transaction
        //--------------------------------------------------

        $pdo->exec(
            'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY'
        );

        $pdo->beginTransaction();

        try {

            $result = self::readClaimedJob($pdo, $jobId, $workerId, false);
            $pdo->commit();
            return $result;


        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }
    }

    //--------------------------------------------------
    // Mark obsolete synchronization job as superseded
    //--------------------------------------------------

    public static function markJobSuperseded(
        PDO $pdo,
        int $jobId,
        string $workerId
    ): void {

        self::validateClaimedJobRequest($pdo, $jobId, $workerId);

        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED, READ WRITE');
        $pdo->beginTransaction();

        try {

            $result = self::readClaimedJob($pdo, $jobId, $workerId, true);

            if ($result['decision'] !== 'superseded') {
                throw new LogicException('Synchronization job cannot be superseded.');
            }

            $statement = $pdo->prepare("
                UPDATE api_key_sync_queue
                SET status = 'superseded',
                    completed_at = UTC_TIMESTAMP(),
                    locked_at = NULL,
                    locked_by = NULL,
                    last_error = NULL
                WHERE id = ?
                  AND status = 'processing'
                  AND locked_by = ?
            ");

            $statement->execute([$jobId, $workerId]);

            if ($statement->rowCount() !== 1) {
                throw new RuntimeException('Synchronization job supersede failed.');
            }

            $pdo->commit();

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }
    }

    //--------------------------------------------------
    // Execute claimed synchronization job
    //--------------------------------------------------

    public static function executeClaimedJob(
        PDO $pdo,
        CloudflareKvService $kvService,
        int $jobId,
        string $workerId
    ): array {

        //--------------------------------------------------
        // Inspect claimed job
        //--------------------------------------------------

        $job = self::inspectClaimedJob(
            $pdo,
            $jobId,
            $workerId
        );

        //--------------------------------------------------
        // Skip superseded job
        //--------------------------------------------------

        if ($job['decision'] === 'superseded') {

            self::markJobSuperseded(
                $pdo,
                $jobId,
                $workerId
            );

            return [
                'job_id' => $jobId,
                'status' => 'superseded'
            ];
        }

        //--------------------------------------------------
        // Reject inconsistent job
        //--------------------------------------------------

        if ($job['decision'] !== 'synchronize') {

            throw new RuntimeException(
                'Inconsistent synchronization job: '
                . $job['reason']
            );
        }

        //--------------------------------------------------
        // Synchronize API key with Cloudflare KV
        //--------------------------------------------------

        try {

            $result = self::synchronizeKey(
                $pdo,
                $kvService,
                $job['api_key_id']
            );

        } catch (Throwable $exception) {

            self::markJobFailed(
                $pdo,
                $jobId,
                $workerId,
                $exception
            );

            return [
                'job_id' => $jobId,
                'status' => 'unsuccessful'
            ];
        }

        //--------------------------------------------------
        // Register successful synchronization
        //--------------------------------------------------

        self::markJobCompleted(
            $pdo,
            $jobId,
            $workerId,
            $result['sync_version']
        );

        //--------------------------------------------------
        // Return successful Cloudflare write result
        //--------------------------------------------------

        return [
            'job_id'       => $jobId,
            'status'       => 'synchronized',
            'sync_version' => $result['sync_version'],
            'active'       => $result['active']
        ];
    }

    //--------------------------------------------------
    // Complete successfully synchronized job
    //--------------------------------------------------

    public static function markJobCompleted(
        PDO $pdo,
        int $jobId,
        string $workerId,
        int $syncedVersion
    ): void {

        self::validateClaimedJobRequest(
            $pdo,
            $jobId,
            $workerId
        );

        if ($syncedVersion <= 0) {
            throw new InvalidArgumentException(
                'Invalid synchronized version.'
            );
        }

        $pdo->exec(
            'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'
        );

        $pdo->beginTransaction();

        try {

            //--------------------------------------------------
            // Retrieve API key ID
            //--------------------------------------------------

            $statement = $pdo->prepare("
                SELECT api_key_id
                FROM api_key_sync_queue
                WHERE id = ?
            ");

            $statement->execute([$jobId]);

            $apiKeyId = $statement->fetchColumn();

            if ($apiKeyId === false) {
                throw new DomainException(
                    'Synchronization job not found.'
                );
            }

            //--------------------------------------------------
            // Lock API key before queue job
            //--------------------------------------------------

            $statement = $pdo->prepare("
                SELECT
                    sync_version,
                    synced_version
                FROM api_keys
                WHERE id = ?
                FOR UPDATE
            ");

            $statement->execute([$apiKeyId]);

            $key = $statement->fetch(PDO::FETCH_ASSOC);

            if ($key === false) {
                throw new DomainException(
                    'API key not found.'
                );
            }

            //--------------------------------------------------
            // Lock and validate claimed job
            //--------------------------------------------------

            $statement = $pdo->prepare("
                SELECT
                    api_key_id,
                    sync_version,
                    status,
                    locked_by
                FROM api_key_sync_queue
                WHERE id = ?
                FOR UPDATE
            ");

            $statement->execute([$jobId]);

            $job = $statement->fetch(PDO::FETCH_ASSOC);

            if (
                $job === false
                || (int) $job['api_key_id'] !== (int) $apiKeyId
                || $job['status'] !== 'processing'
                || $job['locked_by'] !== $workerId
            ) {
                throw new LogicException(
                    'Synchronization job is not owned by worker.'
                );
            }

            //--------------------------------------------------
            // Validate successfully written version
            //--------------------------------------------------

            if (
                (int) $job['sync_version'] <= 0
                || $syncedVersion < (int) $job['sync_version']
                || $syncedVersion < (int) $key['synced_version']
                || $syncedVersion > (int) $key['sync_version']
            ) {
                throw new LogicException(
                    'Invalid synchronization version state.'
                );
            }

            //--------------------------------------------------
            // Register successful API key synchronization
            //--------------------------------------------------

            $statement = $pdo->prepare("
                UPDATE api_keys
                SET
                    synced_version = ?,
                    last_synced_at = UTC_TIMESTAMP()
                WHERE id = ?
            ");

            $statement->execute([
                $syncedVersion,
                $apiKeyId
            ]);

            //--------------------------------------------------
            // Complete synchronization job
            //--------------------------------------------------

            $statement = $pdo->prepare("
                UPDATE api_key_sync_queue
                SET
                    status = 'completed',
                    completed_at = UTC_TIMESTAMP(),
                    locked_at = NULL,
                    locked_by = NULL,
                    last_error = NULL
                WHERE id = ?
                  AND status = 'processing'
                  AND locked_by = ?
            ");

            $statement->execute([
                $jobId,
                $workerId
            ]);

            if ($statement->rowCount() !== 1) {
                throw new RuntimeException(
                    'Synchronization job completion failed.'
                );
            }

            //--------------------------------------------------
            // Commit successful synchronization
            //--------------------------------------------------

            $pdo->commit();

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }
    }

    /************************************************************************
     *
     * Register synchronization job failure
     *
     ************************************************************************/

    public static function markJobFailed(
        PDO $pdo,
        int $jobId,
        string $workerId,
        Throwable $exception
    ): void {

        //--------------------------------------------------
        // Validate synchronization request
        //--------------------------------------------------

        self::validateClaimedJobRequest(
            $pdo,
            $jobId,
            $workerId
        );

        //--------------------------------------------------
        // Classify synchronization failure
        //--------------------------------------------------

        $failure = self::classifySyncFailure($exception);

        if ($failure['action'] === 'abort') {

            throw new RuntimeException(
                $failure['message']
            );
        }

        //--------------------------------------------------
        // Start independent transaction
        //--------------------------------------------------

        $pdo->exec(
            'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'
        );

        $pdo->beginTransaction();

        try {

            //--------------------------------------------------
            // Lock synchronization job
            //--------------------------------------------------

            $stmt = $pdo->prepare(
                "SELECT
                    status,
                    locked_by,
                    attempts
                 FROM api_key_sync_queue
                 WHERE id = ?
                 FOR UPDATE"
            );

            $stmt->execute([$jobId]);

            $job = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($job === false) {

                throw new DomainException(
                    'Synchronization job not found.'
                );
            }

            //--------------------------------------------------
            // Validate job ownership
            //--------------------------------------------------

            if (
                $job['status'] !== 'processing'
                || $job['locked_by'] !== $workerId
            ) {

                throw new LogicException(
                    'Synchronization job is not owned by worker.'
                );
            }

            //--------------------------------------------------
            // Validate attempt count
            //--------------------------------------------------

            $attempts = (int) $job['attempts'];

            if ($attempts < 1) {

                throw new LogicException(
                    'Invalid synchronization attempt count.'
                );
            }

            //--------------------------------------------------
            // Determine retry delay in seconds
            //--------------------------------------------------

            $retryDelay = match ($attempts) {

                1 => 60,
                2 => 300,
                3 => 900,
                4 => 3600,

                default => null
            };

            //--------------------------------------------------
            // Schedule retry or register permanent failure
            //--------------------------------------------------

            if (
                $failure['action'] === 'retry'
                && $retryDelay !== null
            ) {

                //--------------------------------------------------
                // Schedule next synchronization attempt
                //--------------------------------------------------

                $stmt = $pdo->prepare(
                    "UPDATE api_key_sync_queue
                     SET
                        status = 'pending',
                        next_attempt_at = TIMESTAMPADD(
                            SECOND,
                            ?,
                            UTC_TIMESTAMP()
                        ),
                        last_error = ?,
                        locked_at = NULL,
                        locked_by = NULL,
                        completed_at = NULL
                     WHERE id = ?
                       AND status = 'processing'
                       AND locked_by = ?"
                );

                $stmt->execute([
                    $retryDelay,
                    $failure['message'],
                    $jobId,
                    $workerId
                ]);

            } else {

                //--------------------------------------------------
                // Register permanent synchronization failure
                //--------------------------------------------------

                $stmt = $pdo->prepare(
                    "UPDATE api_key_sync_queue
                     SET
                        status = 'failed',
                        last_error = ?,
                        locked_at = NULL,
                        locked_by = NULL,
                        completed_at = UTC_TIMESTAMP()
                     WHERE id = ?
                       AND status = 'processing'
                       AND locked_by = ?"
                );

                $stmt->execute([
                    $failure['message'],
                    $jobId,
                    $workerId
                ]);
            }

            //--------------------------------------------------
            // Validate queue update
            //--------------------------------------------------

            if ($stmt->rowCount() !== 1) {

                throw new RuntimeException(
                    'Synchronization job failure registration failed.'
                );
            }

            //--------------------------------------------------
            // Commit transaction
            //--------------------------------------------------

            $pdo->commit();

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {

                $pdo->rollBack();
            }

            throw $exception;
        }
    }

    /************************************************************************
     *
     * Recover interrupted synchronization jobs
     *
     ************************************************************************/

    public static function recoverInterruptedJobs(
        PDO $pdo
    ): int {

        //--------------------------------------------------
        // Validate synchronization environment
        //--------------------------------------------------

        self::requireSyncEnvironment($pdo);

        if (!self::ownsSyncLock($pdo)) {

            throw new LogicException(
                'Synchronization lock is required.'
            );
        }

        if ($pdo->inTransaction()) {

            throw new LogicException(
                'An independent transaction is required.'
            );
        }

        //--------------------------------------------------
        // Start independent transaction
        //--------------------------------------------------

        $pdo->exec(
            'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'
        );

        $pdo->beginTransaction();

        try {

            //--------------------------------------------------
            // Recover interrupted synchronization jobs
            //--------------------------------------------------

            $stmt = $pdo->prepare(
                "UPDATE api_key_sync_queue
                 SET
                    status = CASE
                        WHEN attempts >= 5 THEN 'failed'
                        ELSE 'pending'
                    END,
                    next_attempt_at = CASE
                        WHEN attempts >= 5 THEN next_attempt_at
                        ELSE UTC_TIMESTAMP()
                    END,
                    completed_at = CASE
                        WHEN attempts >= 5 THEN UTC_TIMESTAMP()
                        ELSE NULL
                    END,
                    last_error = 'Synchronization interrupted.',
                    locked_at = NULL,
                    locked_by = NULL
                 WHERE status = 'processing'"
            );

            $stmt->execute();

            $recovered = $stmt->rowCount();

            //--------------------------------------------------
            // Commit transaction
            //--------------------------------------------------

            $pdo->commit();

            return $recovered;

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {

                $pdo->rollBack();
            }

            throw $exception;
        }
    }

    /************************************************************************
     *
     * Compare effective and synchronized configurations
     *
     ************************************************************************/

    public static function compareConfigurations(
        array $expected,
        ?array $actual
    ): array {

        //--------------------------------------------------
        // Check missing configuration
        //--------------------------------------------------

        if ($actual === null) {

            return [
                'status'      => 'missing',
                'differences' => []
            ];
        }

        //--------------------------------------------------
        // Define configuration fields
        //--------------------------------------------------

        $fields = [
            'account_id',
            'api_key_id',
            'sync_version',
            'active',
            'allowed_origins',
            'allowed_datasets',
            'expires_at'
        ];

        $differences = [];

        //--------------------------------------------------
        // Compare configuration fields
        //--------------------------------------------------

        foreach ($fields as $field) {

            if (
                !array_key_exists($field, $expected) ||
                !array_key_exists($field, $actual)
            ) {

                $differences[] = $field;

                continue;
            }

            $expectedValue = $expected[$field];
            $actualValue   = $actual[$field];

            //--------------------------------------------------
            // Normalize unordered access lists
            //--------------------------------------------------

            if (
                $field === 'allowed_origins' ||
                $field === 'allowed_datasets'
            ) {

                if (
                    !is_array($expectedValue) ||
                    !is_array($actualValue) ||
                    !array_is_list($expectedValue) ||
                    !array_is_list($actualValue) ||
                    count(array_filter($expectedValue, 'is_string')) !== count($expectedValue) ||
                    count(array_filter($actualValue, 'is_string')) !== count($actualValue)
                ) {

                    $differences[] = $field;

                    continue;
                }

                sort($expectedValue, SORT_STRING);
                sort($actualValue, SORT_STRING);
            }

            //--------------------------------------------------
            // Compare exact values and types
            //--------------------------------------------------

            if ($expectedValue !== $actualValue) {

                $differences[] = $field;
            }
        }

        //--------------------------------------------------
        // Return comparison result
        //--------------------------------------------------

        return [
            'status' => empty($differences)
                ? 'synchronized'
                : 'different',

            'differences' => $differences
        ];
    }

    /************************************************************************
     *
     * Inspect API key synchronization state
     *
     ************************************************************************/

    public static function inspectSynchronization(
        PDO $pdo,
        CloudflareKvService $kvService,
        int $apiKeyId
    ): array {

        //--------------------------------------------------
        // Validate synchronization environment
        //--------------------------------------------------

        self::requireSyncEnvironment($pdo);

        if (!self::ownsSyncLock($pdo)) {

            throw new LogicException(
                'Synchronization lock is required.'
            );
        }

        //--------------------------------------------------
        // Build effective configuration
        //--------------------------------------------------

        $configuration = self::buildEffectiveConfiguration(
            $pdo,
            $apiKeyId
        );

        //--------------------------------------------------
        // Read synchronized configuration
        //--------------------------------------------------

        $actual = $kvService->get(
            $configuration['key_hash']
        );

        //--------------------------------------------------
        // Compare configurations
        //--------------------------------------------------

        $comparison = self::compareConfigurations(
            $configuration['payload'],
            $actual
        );

        //--------------------------------------------------
        // Return synchronization state
        //--------------------------------------------------

        return [
            'api_key_id'   => $apiKeyId,
            'sync_version' => $configuration['payload']['sync_version'],
            'status'       => $comparison['status'],
            'differences'  => $comparison['differences']
        ];
    }

    /************************************************************************
     *
     * Schedule API key reconciliation
     *
     ************************************************************************/

    public static function scheduleReconciliation(
        PDO $pdo,
        array $inspection
    ): array {

        //--------------------------------------------------
        // Validate synchronization environment
        //--------------------------------------------------

        self::requireSyncEnvironment($pdo);

        if (!self::ownsSyncLock($pdo)) {

            throw new LogicException(
                'Synchronization lock is required.'
            );
        }

        if ($pdo->inTransaction()) {

            throw new LogicException(
                'An independent transaction is required.'
            );
        }

        //--------------------------------------------------
        // Validate inspection result
        //--------------------------------------------------

        $apiKeyId = $inspection['api_key_id'] ?? null;
        $observedVersion = $inspection['sync_version'] ?? null;
        $status = $inspection['status'] ?? null;

        if (
            !is_int($apiKeyId) ||
            $apiKeyId <= 0 ||
            !is_int($observedVersion) ||
            $observedVersion <= 0 ||
            !in_array(
                $status,
                ['synchronized', 'missing', 'different'],
                true
            )
        ) {

            throw new InvalidArgumentException(
                'Invalid synchronization inspection.'
            );
        }

        $result = [
            'api_key_id'   => $apiKeyId,
            'sync_version' => $observedVersion,
            'status'       => 'unchanged'
        ];

        if ($status === 'synchronized') {

            return $result;
        }

        //--------------------------------------------------
        // Start independent transaction
        //--------------------------------------------------

        $pdo->exec(
            'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'
        );

        $pdo->beginTransaction();

        try {

            //--------------------------------------------------
            // Lock API key
            //--------------------------------------------------

            $stmt = $pdo->prepare(
                "SELECT
                    sync_version,
                    synced_version,
                    CASE
                        WHEN last_synced_at IS NOT NULL
                         AND last_synced_at >
                             UTC_TIMESTAMP() - INTERVAL 5 MINUTE
                        THEN 1
                        ELSE 0
                    END AS recently_synchronized
                 FROM api_keys
                 WHERE id = ?
                 FOR UPDATE"
            );

            $stmt->execute([$apiKeyId]);

            $key = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($key === false) {

                throw new DomainException(
                    'API key not found.'
                );
            }

            $currentVersion = (int) $key['sync_version'];
            $syncedVersion = (int) $key['synced_version'];

            $result['sync_version'] = $currentVersion;

            //--------------------------------------------------
            // Validate synchronization version
            //--------------------------------------------------

            if (
                $currentVersion <= 0 ||
                $syncedVersion < 0 ||
                $syncedVersion > $currentVersion
            ) {

                throw new LogicException(
                    'Invalid synchronization version state.'
                );
            }

            //--------------------------------------------------
            // Reject stale inspection
            //--------------------------------------------------

            if ($currentVersion !== $observedVersion) {

                $result['status'] = 'stale';

                $pdo->commit();

                return $result;
            }

            //--------------------------------------------------
            // Inspect current synchronization job
            //--------------------------------------------------

            $stmt = $pdo->prepare(
                "SELECT status
                 FROM api_key_sync_queue
                 WHERE api_key_id = ?
                   AND sync_version = ?
                 FOR UPDATE"
            );

            $stmt->execute([
                $apiKeyId,
                $currentVersion
            ]);

            $jobStatus = $stmt->fetchColumn();

            //--------------------------------------------------
            // Determine reconciliation action
            //--------------------------------------------------

            $skipStatus = match ($jobStatus) {

                'pending'    => 'already_pending',
                'processing' => 'already_processing',
                'failed'     => 'blocked',
                default      => null
            };

            if ($skipStatus !== null) {

                $result['status'] = $skipStatus;

                $pdo->commit();

                return $result;
            }

            //--------------------------------------------------
            // Validate remaining queue state
            //--------------------------------------------------

            if (
                $jobStatus !== false &&
                $jobStatus !== 'completed'
            ) {

                throw new LogicException(
                    'Invalid reconciliation queue state.'
                );
            }

            if (
                $jobStatus === 'completed' &&
                $syncedVersion !== $currentVersion
            ) {

                throw new LogicException(
                    'Invalid completed synchronization state.'
                );
            }

            //--------------------------------------------------
            // Allow time for KV propagation
            //--------------------------------------------------

            if ((int) $key['recently_synchronized'] === 1) {

                $result['status'] = 'deferred';

                $pdo->commit();

                return $result;
            }

            //--------------------------------------------------
            // Increment synchronization version
            //--------------------------------------------------

            $newVersion = $currentVersion + 1;

            $stmt = $pdo->prepare(
                "UPDATE api_keys
                 SET sync_version = ?
                 WHERE id = ?
                   AND sync_version = ?"
            );

            $stmt->execute([
                $newVersion,
                $apiKeyId,
                $currentVersion
            ]);

            if ($stmt->rowCount() !== 1) {

                throw new RuntimeException(
                    'Reconciliation version update failed.'
                );
            }

            //--------------------------------------------------
            // Schedule synchronization job
            //--------------------------------------------------

            $stmt = $pdo->prepare(
                "INSERT INTO api_key_sync_queue (
                    api_key_id,
                    sync_version,
                    status,
                    next_attempt_at
                 )
                 VALUES (?, ?, 'pending', UTC_TIMESTAMP())"
            );

            $stmt->execute([
                $apiKeyId,
                $newVersion
            ]);

            if ($stmt->rowCount() !== 1) {

                throw new RuntimeException(
                    'Reconciliation scheduling failed.'
                );
            }

            //--------------------------------------------------
            // Commit reconciliation
            //--------------------------------------------------

            $pdo->commit();

            $result['sync_version'] = $newVersion;
            $result['status'] = 'scheduled';

            return $result;

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {

                $pdo->rollBack();
            }

            throw $exception;
        }
    }

    //--------------------------------------------------
    // Validate claimed job request
    //--------------------------------------------------

    private static function validateClaimedJobRequest(
        PDO $pdo,
        int $jobId,
        string $workerId
    ): void {

        self::requireSyncEnvironment($pdo);

        //--------------------------------------------------
        // Validate input
        //--------------------------------------------------

        if ($jobId <= 0) {
            throw new InvalidArgumentException(
                'Invalid synchronization job ID.'
            );
        }

        if (
            preg_match(
                '/\A[a-zA-Z0-9._:-]{1,100}\z/',
                $workerId
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid synchronization worker ID.'
            );
        }

        //--------------------------------------------------
        // Require exclusive synchronization lock
        //--------------------------------------------------

        if (!self::ownsSyncLock($pdo)) {
            throw new LogicException(
                'Synchronization lock is required.'
            );
        }

        if ($pdo->inTransaction()) {
            throw new LogicException(
                'An independent transaction is required.'
            );
        }
    }

    //--------------------------------------------------
    // Read claimed job and determine synchronization action
    //--------------------------------------------------

    private static function readClaimedJob(
        PDO $pdo,
        int $jobId,
        string $workerId,
        bool $forUpdate
    ): array {

        //--------------------------------------------------
        // Retrieve claimed job and current key version
        //--------------------------------------------------

        $statement = $pdo->prepare("
            SELECT
                q.id,
                q.api_key_id,
                q.sync_version AS job_version,
                q.status,
                q.locked_by,
                k.sync_version AS current_version,
                k.synced_version
            FROM api_key_sync_queue q
            INNER JOIN api_keys k
                ON k.id = q.api_key_id
            WHERE q.id = ?
        " . ($forUpdate ? " FOR UPDATE" : ""));

        $statement->execute([$jobId]);

        $job = $statement->fetch(PDO::FETCH_ASSOC);

        if ($job === false) {
            throw new DomainException(
                'Synchronization job not found.'
            );
        }

        //--------------------------------------------------
        // Validate job ownership
        //--------------------------------------------------

        if (
            $job['status'] !== 'processing'
            || $job['locked_by'] !== $workerId
        ) {
            throw new LogicException(
                'Synchronization job is not owned by worker.'
            );
        }

        //--------------------------------------------------
        // Normalize synchronization versions
        //--------------------------------------------------

        $apiKeyId = (int) $job['api_key_id'];

        $jobVersion =
            (int) $job['job_version'];

        $currentVersion =
            (int) $job['current_version'];

        $syncedVersion =
            (int) $job['synced_version'];

        $decision = 'inconsistent';
        $reason = 'invalid_version_state';

        //--------------------------------------------------
        // Validate version consistency
        //--------------------------------------------------

        if (
            $jobVersion > 0
            && $currentVersion > 0
            && $syncedVersion >= 0
            && $jobVersion <= $currentVersion
            && $syncedVersion <= $currentVersion
        ) {

            //--------------------------------------------------
            // Current version already synchronized
            //--------------------------------------------------

            if ($syncedVersion === $currentVersion) {

                $decision = 'superseded';
                $reason = 'already_synchronized';

            //--------------------------------------------------
            // Job represents current version
            //--------------------------------------------------

            } elseif ($jobVersion === $currentVersion) {

                $decision = 'synchronize';
                $reason = 'current_version';

            //--------------------------------------------------
            // Check replacement synchronization job
            //--------------------------------------------------

            } else {

                $statement = $pdo->prepare("
                    SELECT status
                    FROM api_key_sync_queue
                    WHERE api_key_id = ?
                      AND sync_version = ?
                " . ($forUpdate ? " FOR UPDATE" : ""));

                $statement->execute([
                    $apiKeyId,
                    $currentVersion
                ]);

                $replacementStatus =
                    $statement->fetchColumn();

                if ($replacementStatus === 'pending') {

                    $decision = 'superseded';
                    $reason = 'newer_version_pending';

                } else {

                    $decision = 'inconsistent';
                    $reason = 'replacement_not_pending';
                }
            }
        }

        return [
            'id'              => $jobId,
            'api_key_id'      => $apiKeyId,
            'job_version'     => $jobVersion,
            'current_version' => $currentVersion,
            'synced_version'  => $syncedVersion,
            'decision'        => $decision,
            'reason'          => $reason
        ];
    }

    //--------------------------------------------------
    // Read effective origins
    //--------------------------------------------------

    private static function readEffectiveOrigins(
        PDO $pdo,
        int $apiKeyId
    ): array {

        $statement = $pdo->prepare("
            SELECT origin
            FROM api_key_origins
            WHERE api_key_id = ?
            ORDER BY origin
        ");

        $statement->execute([$apiKeyId]);

        $origins = $statement->fetchAll(
            PDO::FETCH_COLUMN
        );

        foreach ($origins as $origin) {

            if (
                OriginValidator::normalize($origin)
                !== $origin
            ) {
                throw new RuntimeException(
                    'Invalid stored API key origin.'
                );
            }
        }

        return $origins;
    }


    //--------------------------------------------------
    // Read effective dataset permissions
    //--------------------------------------------------

    private static function readEffectiveDatasets(
        PDO $pdo,
        int $apiKeyId,
        int $planId
    ): array {

        $statement = $pdo->prepare("
            SELECT d.code
            FROM api_key_datasets akd
            INNER JOIN datasets d
                ON d.id = akd.dataset_id
            WHERE akd.api_key_id = ?
            ORDER BY d.code
        ");

        $statement->execute([$apiKeyId]);

        $assignedDatasets = $statement->fetchAll(
            PDO::FETCH_COLUMN
        );

        $availableDatasets =
            SubscriptionService::getAvailableDatasets(
                $pdo,
                $planId
            );

        $availableCodes = array_column(
            $availableDatasets,
            'code'
        );

        $effectiveDatasets = array_values(
            array_intersect(
                $assignedDatasets,
                $availableCodes
            )
        );

        sort($effectiveDatasets, SORT_STRING);

        return $effectiveDatasets;
    }


    //--------------------------------------------------
    // Format expiration as ISO 8601 UTC
    //--------------------------------------------------

    private static function formatExpiration(
        string $expiresAt
    ): string {

        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $expiresAt,
            new DateTimeZone('UTC')
        );

        if (
            $date === false
            || $date->format('Y-m-d H:i:s') !== $expiresAt
        ) {
            throw new RuntimeException(
                'Invalid API key expiration date.'
            );
        }

        return $date->format('Y-m-d\TH:i:s\Z');
    }

    //--------------------------------------------------
    // Validate synchronization execution environment
    //--------------------------------------------------

    private static function requireSyncEnvironment(
        PDO $pdo
    ): void {

        if (
            PHP_SAPI !== 'cli'
            || getenv('APP_ENV') !== 'local'
        ) {
            throw new LogicException(
                'Invalid synchronization environment.'
            );
        }

        //--------------------------------------------------
        // Validate database environment
        //--------------------------------------------------

        $database = $pdo
            ->query('SELECT DATABASE()')
            ->fetchColumn();

        if (
            $database !==
            'u310942610_3dtiles_local'
        ) {
            throw new LogicException(
                'Invalid synchronization database.'
            );
        }
    }

    //--------------------------------------------------
    // Classify synchronization failure
    //--------------------------------------------------

    private static function classifySyncFailure(
        Throwable $exception
    ): array {

        //--------------------------------------------------
        // Database failures
        //--------------------------------------------------

        if ($exception instanceof PDOException) {

            return [
                'action'  => 'abort',
                'message' => 'Database operation failed.'
            ];
        }

        //--------------------------------------------------
        // Cloudflare HTTP failures
        //--------------------------------------------------

        if ($exception instanceof CloudflareKvHttpException) {

            $status = (int) $exception->getCode();

            $retryable =
                $status === 408
                || $status === 429
                || ($status >= 500 && $status <= 599);

            return [
                'action'  => $retryable ? 'retry' : 'failed',
                'message' => 'Cloudflare HTTP error: ' . $status
            ];
        }

        //--------------------------------------------------
        // Cloudflare transport failures
        //--------------------------------------------------

        if ($exception instanceof CloudflareKvTransportException) {

            $errorCode = (int) $exception->getCode();

            $retryable = in_array(
                $errorCode,
                [
                    CURLE_COULDNT_RESOLVE_PROXY,
                    CURLE_COULDNT_RESOLVE_HOST,
                    CURLE_COULDNT_CONNECT,
                    CURLE_OPERATION_TIMEDOUT,
                    CURLE_GOT_NOTHING,
                    CURLE_SEND_ERROR,
                    CURLE_RECV_ERROR
                ],
                true
            );

            return [
                'action'  => $retryable ? 'retry' : 'failed',
                'message' => 'Cloudflare transport error: '
                    . $errorCode
            ];
        }

        //--------------------------------------------------
        // Invalid configuration or synchronization state
        //--------------------------------------------------

        if (
            $exception instanceof InvalidArgumentException
            || $exception instanceof DomainException
        ) {

            return [
                'action'  => 'failed',
                'message' => 'Invalid synchronization configuration.'
            ];
        }

        //--------------------------------------------------
        // Unexpected failures
        //--------------------------------------------------

        return [
            'action'  => 'abort',
            'message' => 'Unexpected synchronization failure.'
        ];
    }

}