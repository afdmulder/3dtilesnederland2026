<?php

declare(strict_types=1);

/************************************************************************
 *
 * 3DTilesNederland API key synchronization worker
 *
 ************************************************************************/

//--------------------------------------------------
// Restrict execution to explicit LOCAL CLI or the private TEST entrypoint
//--------------------------------------------------

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

$isTestWorker = defined('TILES_TEST_KEY_SYNC_WORKER') && TILES_TEST_KEY_SYNC_WORKER === true;
$requiredEnv = $isTestWorker ? 'test' : 'local';
if (getenv('MIGRATION_ENV') !== $requiredEnv) {
    fwrite(STDERR, $isTestWorker ? "Explicit TEST environment required.\n" : "Explicit LOCAL environment required.\n");
    exit(1);
}
$checkOnly = $isTestWorker && ($argv[1] ?? '') === '--check';

ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');

$pdo = null;
$locked = false;
$exitCode = 0;
$started = hrtime(true);
$maxJobs = 100;
$maxDuration = 50_000_000_000;
$recovered = 0;
$processed = 0;
$counts = [
    'synchronized' => 0,
    'superseded' => 0,
    'unsuccessful' => 0
];
$reason = 'error';
$stage = 'initialization';

try {

    //--------------------------------------------------
    // Initialize database and environment-specific Cloudflare service
    //--------------------------------------------------

    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/../lib/ApiKeySyncService.php';

    $pdo = database_pdo();

    if (
        getenv('APP_ENV') !== $requiredEnv ||
        $pdo->query('SELECT DATABASE()')->fetchColumn() !==
            ApiKeyRuntime::database($requiredEnv) ||
        !ApiKeyRuntime::syncAllowed()
    ) {
        throw new LogicException('Synchronization scope unavailable.');
    }

    $kvService = new CloudflareKvService();
    $workerId = 'sync-' . bin2hex(random_bytes(16));

    if ($isTestWorker && $checkOnly) {
        // Only a read of a random nonexistent hash, no queue or KV changes.
        $stage = 'TEST KV read-only probe';
        if ($kvService->get(hash('sha256', random_bytes(32))) !== null) {
            throw new RuntimeException('Unexpected probe record.');
        }
        $stage = 'TEST lock probe';
        $locked = ApiKeySyncService::acquireSyncLock($pdo);
        if (!$locked) {
            throw new RuntimeException('TEST lock busy.');
        }
        $reason = 'check_ok';
    } else {

        //--------------------------------------------------
        // Acquire exclusive synchronization lock
        //--------------------------------------------------

        $stage = 'lock acquisition';
        $locked = ApiKeySyncService::acquireSyncLock($pdo);

        if (!$locked) {
            $reason = 'lock_busy';
        } else {

            //--------------------------------------------------
            // Recover interrupted jobs
            //--------------------------------------------------

            $stage = 'recovery';
            $recovered = ApiKeySyncService::recoverInterruptedJobs($pdo);

            //--------------------------------------------------
            // Process available jobs within run limits
            //--------------------------------------------------

            $reason = 'time_limit';

            while ($processed < $maxJobs &&
                   hrtime(true) - $started < $maxDuration) {

                $stage = 'claim';
                $job = ApiKeySyncService::claimNextJob($pdo, $workerId);

                if ($job === null) {
                    $reason = 'queue_empty';
                    break;
                }

                $stage = 'execution';
                $result = ApiKeySyncService::executeClaimedJob(
                    $pdo,
                    $kvService,
                    $job['id'],
                    $workerId
                );

                $status = $result['status'];

                if (!array_key_exists($status, $counts)) {
                    throw new LogicException('Unexpected execution status.');
                }

                ++$counts[$status];
                ++$processed;
            }

            if ($processed >= $maxJobs) {
                $reason = 'job_limit';
            }
        }
    }

} catch (Throwable $exception) {

    //--------------------------------------------------
    // Report safe error context without sensitive details
    //--------------------------------------------------

    $exitCode = 1;
    $reason = 'error';
    fwrite(STDERR, "Synchronization failed during {$stage}.\n");

} finally {

    //--------------------------------------------------
    // Release exclusive lock even after failure
    //--------------------------------------------------

    if ($locked) {
        try {
            ApiKeySyncService::releaseSyncLock($pdo);
        } catch (Throwable $exception) {
            $exitCode = 1;
            $reason = 'error';
            fwrite(STDERR, "Synchronization lock release failed.\n");
        }
    }
}

//--------------------------------------------------
// Report run summary
//--------------------------------------------------

if ($isTestWorker && $reason === 'check_ok' && $exitCode === 0) {
    echo "PASS | TEST database, TEST KV namespace, read-only KV probe, exclusive lock released\n";
}
if ($isTestWorker && $counts['unsuccessful'] > 0) $exitCode = 1;
if ($isTestWorker) {
    echo 'TEST API-key sync ';
}
printf(
    "[%s] reason=%s recovered=%d processed=%d synchronized=%d superseded=%d unsuccessful=%d duration_ms=%d\n",
    gmdate('Y-m-d\TH:i:s\Z'),
    $reason,
    $recovered,
    $processed,
    $counts['synchronized'],
    $counts['superseded'],
    $counts['unsuccessful'],
    (int) ((hrtime(true) - $started) / 1_000_000)
);

exit($exitCode);
