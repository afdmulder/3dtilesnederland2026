<?php

declare(strict_types=1);

/************************************************************************
 *
 * 3DTilesNederland API key reconciliation worker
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
$maxKeys = 100;
$maxDuration = 50_000_000_000;
$processed = 0;
$counts = [
    'unchanged' => 0,
    'scheduled' => 0,
    'stale' => 0,
    'already_pending' => 0,
    'already_processing' => 0,
    'blocked' => 0,
    'deferred' => 0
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

    //--------------------------------------------------
    // Acquire exclusive synchronization lock
    //--------------------------------------------------

    $stage = 'lock acquisition';
    $locked = ApiKeySyncService::acquireSyncLock($pdo);

    if (!$locked) {
        $reason = 'lock_busy';
    } else {

        //--------------------------------------------------
        // Load cursor from private LOCAL directory
        //--------------------------------------------------

        $stage = 'cursor initialization';
        $home = getenv('HOME');
        if (!$home || !str_starts_with($home, '/')) {
            throw new RuntimeException('Private directory required.');
        }
        $directory = $home . '/private/3dtilesnederland/reconciliation/local';
        umask(0077);
        if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
            throw new RuntimeException('Cursor directory creation failed.');
        }
        $cursorFile = $directory . '/cursor';
        $cursor = 0;
        if (file_exists($cursorFile)) {
            $value = file_get_contents($cursorFile);
            if ($value === false || !preg_match('/\A(?:0|[1-9][0-9]*)\n?\z/', $value)
                || (string) (int) trim($value) !== trim($value)) {
                throw new RuntimeException('Invalid cursor.');
            }
            $cursor = (int) trim($value);
        }

        //--------------------------------------------------
        // Persist progress atomically under synchronization lock
        //--------------------------------------------------

        $saveCursor = static function (int $id) use ($cursorFile): void {
            $temporary = $cursorFile . '.tmp';
            $value = $id . "\n";
            if (file_put_contents($temporary, $value) !== strlen($value)
                || !rename($temporary, $cursorFile)) {
                throw new RuntimeException('Cursor update failed.');
            }
        };

        //--------------------------------------------------
        // Inspect one bounded batch, including inactive keys
        //--------------------------------------------------

        $stage = 'selection';
        $stmt = $pdo->prepare('SELECT id FROM api_keys WHERE id > ? ORDER BY id LIMIT 100');
        $stmt->execute([$cursor]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt->closeCursor();
        $reason = 'time_limit';

        foreach ($ids as $id) {
            if ($processed >= $maxKeys || hrtime(true) - $started >= $maxDuration) {
                break;
            }
            $stage = 'inspection';
            $inspection = ApiKeySyncService::inspectSynchronization($pdo, $kvService, (int) $id);
            $stage = 'scheduling';
            $result = ApiKeySyncService::scheduleReconciliation($pdo, $inspection);
            $status = $result['status'];
            if (!array_key_exists($status, $counts)) {
                throw new LogicException('Unexpected reconciliation status.');
            }
            $stage = 'cursor update';
            $saveCursor((int) $id);
            ++$counts[$status];
            ++$processed;
        }

        if ($processed === count($ids) && count($ids) < $maxKeys) {
            $stage = 'cursor reset';
            $saveCursor(0);
            $reason = 'scan_complete';
        } elseif ($processed >= $maxKeys) {
            $reason = 'key_limit';
        }
    }

} catch (Throwable $exception) {

    //--------------------------------------------------
    // Report safe error context without sensitive details
    //--------------------------------------------------

    $exitCode = 1;
    $reason = 'error';
    fwrite(STDERR, "Reconciliation failed during {$stage}.\n");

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
    "[%s] reason=%s processed=%d unchanged=%d scheduled=%d stale=%d already_pending=%d already_processing=%d blocked=%d deferred=%d duration_ms=%d\n",
    gmdate('Y-m-d\TH:i:s\Z'),
    $reason,
    $processed,
    $counts['unchanged'],
    $counts['scheduled'],
    $counts['stale'],
    $counts['already_pending'],
    $counts['already_processing'],
    $counts['blocked'],
    $counts['deferred'],
    (int) ((hrtime(true) - $started) / 1_000_000)
);

exit($exitCode);
