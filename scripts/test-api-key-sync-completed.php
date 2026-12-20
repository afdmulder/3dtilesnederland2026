<?php
declare(strict_types=1);

//--------------------------------------------------
// Isolated completion tests
//--------------------------------------------------
if (PHP_SAPI !== 'cli' || getenv('MIGRATION_ENV') !== 'local') { exit(1); }
ini_set('zend.exception_ignore_args', '1');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/ApiKeySyncService.php';
$pdo = database_pdo();
if (getenv('APP_ENV') !== 'local' || $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'u310942610_3dtiles_local' || $pdo->getAttribute(PDO::ATTR_PERSISTENT)) { throw new RuntimeException('Invalid test connection.'); }
$passed = $failed = 0;
function check(bool $ok, string $label): void {
    global $passed;
    if (!$ok) { throw new RuntimeException('Assertion failed: '.$label); }
    ++$passed;
    echo '[PASS] '.$label.PHP_EOL;
}
function reject(callable $fn, string $class, string $message): bool {
    try { $fn(); } catch (Throwable $e) { return get_class($e) === $class && $e->getMessage() === $message; }
    return false;
}
function snapshot(PDO $pdo): array {
    return [$pdo->query('SELECT * FROM api_keys ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), $pdo->query('SELECT * FROM api_key_sync_queue ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)];
}
$locked = false;
$temporary = [];
$worker = 'complete-test';
$mark = fn(int $id=1, string $owner='complete-test', int $version=6) => ApiKeySyncService::markJobCompleted($pdo,$id,$owner,$version);
try {
    check(reject($mark,LogicException::class,'Synchronization lock is required.'),'Completion requires lock');
    $locked = ApiKeySyncService::acquireSyncLock($pdo);
    check($locked,'Exclusive lock acquired');
    //--------------------------------------------------
    // Shadow both tables on this connection only.
    // Minimal key schema contains only inspected fields.
    //--------------------------------------------------
    $pdo->exec('CREATE TEMPORARY TABLE api_keys (id BIGINT UNSIGNED PRIMARY KEY, sync_version BIGINT UNSIGNED NOT NULL, synced_version BIGINT UNSIGNED NOT NULL, last_synced_at DATETIME NULL) ENGINE=InnoDB');
    $temporary[] = 'api_keys';
    $pdo->exec('CREATE TEMPORARY TABLE sync_complete_template LIKE api_key_sync_queue');
    $temporary[] = 'sync_complete_template';
    $pdo->exec('CREATE TEMPORARY TABLE api_key_sync_queue LIKE sync_complete_template');
    $temporary[] = 'api_key_sync_queue';
    $pdo->exec("INSERT INTO api_keys VALUES (1,8,5,'2026-01-01 00:00:00')");
    $pdo->exec("INSERT INTO api_key_sync_queue (id,api_key_id,sync_version,status,attempts,locked_by,locked_at,last_error) VALUES (1,1,6,'processing',2,'complete-test',UTC_TIMESTAMP(),'Previous failure')");
    $pdo->exec("INSERT INTO api_key_sync_queue (id,api_key_id,sync_version,status) VALUES (2,1,8,'pending')");
    $before = snapshot($pdo);
    foreach ([
        [0,$worker,6,InvalidArgumentException::class,'Invalid synchronization job ID.'],
        [1,'bad worker',6,InvalidArgumentException::class,'Invalid synchronization worker ID.'],
        [1,$worker,0,InvalidArgumentException::class,'Invalid synchronized version.'],
        [99,$worker,6,DomainException::class,'Synchronization job not found.'],
        [1,'other',6,LogicException::class,'Synchronization job is not owned by worker.'],
        [2,$worker,8,LogicException::class,'Synchronization job is not owned by worker.'],
        [1,$worker,5,LogicException::class,'Invalid synchronization version state.'],
        [1,$worker,9,LogicException::class,'Invalid synchronization version state.'],
    ] as $i=>[$id,$owner,$version,$class,$message]) {
        check(reject(fn()=>$mark($id,$owner,$version),$class,$message),'Invalid request '.($i+1).' rejected');
        check(snapshot($pdo)===$before && !$pdo->inTransaction(),'Invalid request '.($i+1).' preserves state');
    }
    $pdo->beginTransaction();
    check(reject($mark,LogicException::class,'An independent transaction is required.') && $pdo->inTransaction(),'Caller transaction preserved');
    $pdo->rollBack();
    $pdo->exec('UPDATE api_keys SET synced_version=7 WHERE id=1');
    $before=snapshot($pdo);
    check(reject($mark,LogicException::class,'Invalid synchronization version state.'),'Version regression rejected');
    check(snapshot($pdo)===$before && !$pdo->inTransaction(),'Version regression preserves state');
    //--------------------------------------------------
    // Verify exact completion state for each written version
    //--------------------------------------------------
    foreach ([[6,6],[8,6],[8,7],[8,8]] as $i=>[$current,$written]) {
        $pdo->prepare("UPDATE api_keys SET sync_version=?,synced_version=5,last_synced_at='2026-01-01 00:00:00' WHERE id=1")->execute([$current]);
        $pdo->exec("UPDATE api_key_sync_queue SET status='processing',locked_by='complete-test',locked_at=UTC_TIMESTAMP(),completed_at=NULL,last_error='Previous failure' WHERE id=1");
        $pdo->exec('DELETE FROM api_key_sync_queue WHERE id=2');
        if ($current>6) { $pdo->prepare("INSERT INTO api_key_sync_queue (id,api_key_id,sync_version,status) VALUES (2,1,?,'pending')")->execute([$current]); }
        $before=snapshot($pdo);
        $start=$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        $mark(1,$worker,$written);
        $end=$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        $after=snapshot($pdo);
        $key=$before[0][0];
        $key['synced_version']=$after[0][0]['synced_version'];
        $key['last_synced_at']=$after[0][0]['last_synced_at'];
        check($key===$after[0][0] && (int)$key['synced_version']===$written && $key['last_synced_at'] >= $start && $key['last_synced_at'] <= $end,'Case '.($i+1).' exact key administration');
        $job=$before[1][0];
        $job['status']='completed';
        $job['locked_at']=$job['locked_by']=$job['last_error']=null;
        $job['completed_at']=$after[1][0]['completed_at'];
        $job['updated_at']=$after[1][0]['updated_at'];
        check($job===$after[1][0] && $job['completed_at'] >= $start && $job['completed_at'] <= $end,'Case '.($i+1).' exact queue administration');
        check(array_slice($before[1],1)===array_slice($after[1],1) && !$pdo->inTransaction(),'Case '.($i+1).' newer jobs unchanged and transaction closed');
        check(reject(fn()=>$mark(1,$worker,$written),LogicException::class,'Synchronization job is not owned by worker.'),'Case '.($i+1).' duplicate completion rejected');
    }
    //--------------------------------------------------
    // Force failure of second UPDATE and verify rollback
    //--------------------------------------------------
    $pdo->exec("UPDATE api_keys SET synced_version=5 WHERE id=1");
    $pdo->exec("UPDATE api_key_sync_queue SET status='processing',locked_by='complete-test',locked_at=UTC_TIMESTAMP(),completed_at=NULL WHERE id=1");
    $pdo->exec("ALTER TABLE api_key_sync_queue ADD CONSTRAINT completion_test_failure CHECK (status <> 'completed' OR attempts <> 2)");
    $before=snapshot($pdo);
    $rejected=false;
    try { $mark(); } catch (PDOException $e) { $rejected=(int)($e->errorInfo[1]??0)===4025; }
    check($rejected,'Completion UPDATE rejected by CHECK constraint');
    check(snapshot($pdo)===$before && !$pdo->inTransaction(),'Both updates rolled back');
    $pdo->exec('UPDATE api_key_sync_queue SET attempts=3 WHERE id=1');
    $mark();
    check((int)snapshot($pdo)[0][0]['synced_version']===6 && snapshot($pdo)[1][0]['status']==='completed','Connection usable after rollback');
} catch (Throwable $e) {
    ++$failed;
    echo '[ERROR] '.get_class($e).' code='.$e->getCode().' line='.$e->getLine().PHP_EOL;
    if ($e instanceof PDOException) { echo 'MariaDB error: '.($e->errorInfo[1]??'unknown').PHP_EOL; }
    elseif (str_starts_with($e->getMessage(),'Assertion failed: ')) { echo $e->getMessage().PHP_EOL; }
} finally {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    foreach (array_reverse($temporary) as $table) {
        try { $pdo->exec('DROP TEMPORARY TABLE '.$table); check(true,'Temporary table removed: '.$table); }
        catch (Throwable $e) { ++$failed; echo '[ERROR] Temporary table cleanup failed.'.PHP_EOL; }
    }
    if ($locked) {
        try { ApiKeySyncService::releaseSyncLock($pdo); check(!ApiKeySyncService::ownsSyncLock($pdo),'Exclusive lock released'); }
        catch (Throwable $e) { ++$failed; echo '[ERROR] Lock cleanup failed.'.PHP_EOL; }
    }
}
echo "\nPassed: $passed\nFailed: $failed\nResult: ".($failed===0?'OK':'FAILED').PHP_EOL;
exit($failed===0?0:1);
