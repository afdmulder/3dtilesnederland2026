<?php

declare(strict_types=1);

//--------------------------------------------------
// 3DTilesNederland synchronization lock tests
//--------------------------------------------------

if (PHP_SAPI !== 'cli' || getenv('MIGRATION_ENV') !== 'local') {
    exit(1);
}
ini_set('zend.exception_ignore_args', '1');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/ApiKeySyncService.php';

function connection(): PDO {
    $pdo = database_pdo();
    if (getenv('APP_ENV') !== 'local' ||
        $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'u310942610_3dtiles_local' ||
        $pdo->getAttribute(PDO::ATTR_PERSISTENT)) {
        throw new RuntimeException('Invalid test connection.');
    }
    return $pdo;
}

function rejected(callable $action, string $class, string $message): bool {
    try { $action(); }
    catch (Throwable $e) {
        return get_class($e) === $class && $e->getMessage() === $message;
    }
    return false;
}

//--------------------------------------------------
// Independent worker (separate physical connection)
//--------------------------------------------------

if (($argv[1] ?? '') === '--worker') {
    try {
        $pdo = connection();
        echo 'READY ' . $pdo->query('SELECT CONNECTION_ID()')->fetchColumn() . PHP_EOL;
        fflush(STDOUT);
        while (($line = fgets(STDIN)) !== false) {
            $command = trim($line);
            if ($command === 'exit') { exit(0); }
            $result = match ($command) {
                'owns' => ApiKeySyncService::ownsSyncLock($pdo),
                'acquire' => ApiKeySyncService::acquireSyncLock($pdo),
                'reject-release' => rejected(fn() => ApiKeySyncService::releaseSyncLock($pdo), RuntimeException::class, 'Unable to release synchronization lock.'),
                default => throw new LogicException('Invalid worker command.')
            };
            echo ($result ? 'TRUE' : 'FALSE') . PHP_EOL;
            fflush(STDOUT);
        }
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Worker failure: ' . get_class($e) . PHP_EOL);
        exit(1);
    }
}

$passed = 0;
$label = 'Initialization';
function check(bool $ok, string $name): void {
    global $passed, $label;
    $label = $name;
    if (!$ok) { throw new RuntimeException('Check failed.'); }
    ++$passed;
    echo "[PASS] $name\n";
}
function readWorkerLine($pipe): string {
    stream_set_timeout($pipe, 60);
    $line = fgets($pipe);
    if ($line === false) { throw new RuntimeException('Worker response missing.'); }
    return trim($line);
}
function command(array $pipes, string $command): string {
    $line = $command . PHP_EOL;
    if (fwrite($pipes[0], $line) !== strlen($line)) {
        throw new RuntimeException('Worker command failed.');
    }
    fflush($pipes[0]);
    return readWorkerLine($pipes[1]);
}

//--------------------------------------------------
// Test lock lifecycle without modifying database rows
//--------------------------------------------------

$pdo = null;
$process = null;
$pipes = [];
$owned = false;
$failed = 0;
$lock = '3dtilesnederland:local:api-key-sync';
try {
    $pdo = connection();
    $id = (string)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $statement = $pdo->prepare('SELECT IS_FREE_LOCK(?)');
    $statement->execute([$lock]);
    check((string)$statement->fetchColumn() === '1', 'Lock initially free');
    check(ApiKeySyncService::acquireSyncLock($pdo), 'Parent acquires lock');
    $owned = true;
    check(ApiKeySyncService::ownsSyncLock($pdo), 'Parent owns lock');
    $process = proc_open([PHP_BINARY, __FILE__, '--worker'],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Worker startup failed.'); }
    $ready = readWorkerLine($pipes[1]);
    check(preg_match('/^READY ([0-9]+)$/D', $ready, $match) === 1 && $match[1] !== $id, 'Independent worker connection');
    check(command($pipes, 'owns') === 'FALSE', 'Worker does not own lock');
    check(command($pipes, 'acquire') === 'FALSE', 'Worker cannot acquire occupied lock');
    check(rejected(fn() => ApiKeySyncService::acquireSyncLock($pdo), LogicException::class, 'Synchronization lock already owned.'), 'Recursive acquisition rejected');
    check(command($pipes, 'reject-release') === 'TRUE', 'Foreign release rejected');
    check(ApiKeySyncService::ownsSyncLock($pdo), 'Parent retains lock after rejected release');
    $pdo->beginTransaction();
    $pdo->commit();
    check(ApiKeySyncService::ownsSyncLock($pdo), 'Lock survives commit');
    $pdo->beginTransaction();
    $pdo->rollBack();
    check(ApiKeySyncService::ownsSyncLock($pdo), 'Lock survives rollback');
    ApiKeySyncService::releaseSyncLock($pdo);
    $owned = false;
    check(!ApiKeySyncService::ownsSyncLock($pdo), 'Parent releases lock');
    check(command($pipes, 'acquire') === 'TRUE', 'Worker acquires released lock');
    check(command($pipes, 'owns') === 'TRUE', 'Worker owns lock');
    check(!ApiKeySyncService::acquireSyncLock($pdo), 'Parent excluded by worker');
    fwrite($pipes[0], "exit\n");
    fflush($pipes[0]);
    $deadline = microtime(true) + 15;
    do {
        $status = proc_get_status($process);
        if (!$status['running']) { break; }
        if (microtime(true) >= $deadline) { throw new RuntimeException('Worker exit timeout.'); }
        usleep(100000);
    } while (true);
    check($status['exitcode'] === 0, 'Worker exits without explicit release');
    $deadline = microtime(true) + 15;
    do {
        $owned = ApiKeySyncService::acquireSyncLock($pdo);
        if ($owned) { break; }
        usleep(200000);
    } while (microtime(true) < $deadline);
    check($owned, 'Lock automatically released on worker disconnect');
    ApiKeySyncService::releaseSyncLock($pdo);
    $owned = false;
    try {
        putenv('APP_ENV=invalid-test');
        check(rejected(fn() => ApiKeySyncService::acquireSyncLock($pdo), LogicException::class, 'Invalid synchronization environment.'), 'Wrong environment rejected');
    } finally { putenv('APP_ENV=local'); }
    // Use an in-memory PDO double; never connect to TEST or PROD.
    $wrongDatabase = new class extends PDO {
        public function __construct() {}
        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
            if ($query !== 'SELECT DATABASE()') { throw new LogicException('Unexpected SQL.'); }
            return new class extends PDOStatement {
                public function fetchColumn(int $column = 0): mixed { return 'invalid_database'; }
            };
        }
    };
    check(rejected(fn() => ApiKeySyncService::acquireSyncLock($wrongDatabase), LogicException::class, 'Invalid synchronization database.'), 'Wrong database rejected');
    $statement->execute([$lock]);
    check((string)$statement->fetchColumn() === '1', 'Final lock free');
} catch (Throwable $e) {
    ++$failed;
    fwrite(STDERR, '[FAIL] ' . $label . ' (' . get_class($e) . ')' . PHP_EOL);
} finally {
    if (is_resource($process)) {
        if (proc_get_status($process)['running']) { proc_terminate($process, 9); }
        foreach ($pipes as $pipe) { fclose($pipe); }
        proc_close($process);
    }
    if ($pdo !== null) {
        try {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($owned && ApiKeySyncService::ownsSyncLock($pdo)) {
                ApiKeySyncService::releaseSyncLock($pdo);
            }
        } catch (Throwable $e) {
            ++$failed;
            fwrite(STDERR, "[FAIL] Cleanup; connection closes on exit.\n");
        }
    }
}
echo "\nPassed: $passed\nFailed: $failed\nResult: " . ($failed === 0 ? 'OK' : 'FAILED') . PHP_EOL;
exit($failed === 0 ? 0 : 1);
