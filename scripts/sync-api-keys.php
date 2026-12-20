<?php

declare(strict_types=1);

/************************************************************************
 *
 * 3DTilesNederland API key synchronization worker
 *
 ************************************************************************/

//--------------------------------------------------
// Restrict execution to explicit LOCAL CLI
//--------------------------------------------------

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

if (getenv('MIGRATION_ENV') !== 'local') {
    fwrite(STDERR, "Explicit LOCAL environment required.\n");
    exit(1);
}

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
    // Initialize database and Cloudflare TEST service
    //--------------------------------------------------

    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/../lib/ApiKeySyncService.php';

    $pdo = database_pdo();

    if (
        getenv('APP_ENV') !== 'local' ||
        $pdo->query('SELECT DATABASE()')->fetchColumn() !==
            'u310942610_3dtiles_local'
    ) {
        throw new LogicException('LOCAL database required.');
    }

    $kvService = new CloudflareKvService();
    $workerId = 'sync-' . bin2hex(random_bytes(16));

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
