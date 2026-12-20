<?php
declare(strict_types=1);

//--------------------------------------------------
// Isolated synchronization recovery tests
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
$recover = fn() => ApiKeySyncService::recoverInterruptedJobs($pdo);
try {
    //--------------------------------------------------
    // Shadow permanent tables before any mutation
    //--------------------------------------------------
    $pdo->exec('CREATE TEMPORARY TABLE api_keys (id BIGINT UNSIGNED PRIMARY KEY, sync_version BIGINT UNSIGNED NOT NULL, synced_version BIGINT UNSIGNED NOT NULL, last_synced_at DATETIME NULL) ENGINE=InnoDB');
    $temporary[] = 'api_keys';
    $pdo->exec('CREATE TEMPORARY TABLE sync_recovery_template LIKE api_key_sync_queue');
    $temporary[] = 'sync_recovery_template';
    $pdo->exec('CREATE TEMPORARY TABLE api_key_sync_queue LIKE sync_recovery_template');
    $temporary[] = 'api_key_sync_queue';
    $pdo->exec("INSERT INTO api_keys VALUES (1,9,2,'2026-01-01 00:00:00')");
    $insert = $pdo->prepare("INSERT INTO api_key_sync_queue (id,api_key_id,sync_version,status,attempts,next_attempt_at,locked_at,locked_by,last_error,completed_at) VALUES (?,1,?,?,?,'2026-01-01 00:00:00',?,?,?,?)");
    foreach ([0,1,4,5,6] as $i=>$attempts) {
        $id=$i+1;
        $insert->execute([$id,$id,'processing',$attempts,'2026-01-01 00:00:00','old-worker','Previous failure',null]);
    }
    foreach (['pending','completed','failed','superseded'] as $i=>$status) {
        $id=$i+6;
        $insert->execute([$id,$id,$status,2,null,null,'Previous failure',$status==='pending'?null:'2026-01-01 00:00:00']);
    }
    $before=snapshot($pdo);
    check(reject($recover,LogicException::class,'Synchronization lock is required.'),'Recovery requires lock');
    check(snapshot($pdo)===$before && !$pdo->inTransaction(),'Missing lock preserves state');
    $locked=ApiKeySyncService::acquireSyncLock($pdo);
    check($locked,'Exclusive lock acquired');
    $pdo->beginTransaction();
    check(reject($recover,LogicException::class,'An independent transaction is required.') && $pdo->inTransaction(),'Caller transaction preserved');
    check(snapshot($pdo)===$before,'Caller state unchanged');
    $pdo->rollBack();
    //--------------------------------------------------
    // Force failure of bulk UPDATE before successful recovery
    //--------------------------------------------------
    $pdo->exec("ALTER TABLE api_key_sync_queue ADD CONSTRAINT recovery_test_failure CHECK (status <> 'failed' OR attempts <> 5)");
    $before=snapshot($pdo);
    $rejected=false;
    try { $recover(); } catch (PDOException $e) { $rejected=(int)($e->errorInfo[1]??0)===4025; }
    check($rejected,'Recovery UPDATE rejected by CHECK constraint');
    check(snapshot($pdo)===$before && !$pdo->inTransaction(),'Entire recovery rolled back');
    check(ApiKeySyncService::ownsSyncLock($pdo),'Lock retained after rollback');
    $pdo->exec('ALTER TABLE api_key_sync_queue DROP CONSTRAINT recovery_test_failure');
    //--------------------------------------------------
    // Verify exact recovery state and UTC timestamps
    //--------------------------------------------------
    $before=snapshot($pdo);
    $start=$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
    check($recover()===5,'Five interrupted jobs recovered');
    $end=$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
    $after=snapshot($pdo);
    foreach ([0,1,4,5,6] as $i=>$attempts) {
        $expected=$before[1][$i];
        $actual=$after[1][$i];
        $expected['status']=$attempts>=5?'failed':'pending';
        $expected['locked_at']=$expected['locked_by']=null;
        $expected['last_error']='Synchronization interrupted.';
        $expected['completed_at']=$attempts>=5?$actual['completed_at']:null;
        if ($attempts<5) { $expected['next_attempt_at']=$actual['next_attempt_at']; }
        $expected['updated_at']=$actual['updated_at'];
        check($expected===$actual,'Attempts '.$attempts.' exact queue administration');
        $time=$attempts>=5?$actual['completed_at']:$actual['next_attempt_at'];
        check(is_string($time) && $time >= $start && $time <= $end,'Attempts '.$attempts.' exact UTC timing');
    }
    foreach (['pending','completed','failed','superseded'] as $i=>$status) {
        check($before[1][$i+5]===$after[1][$i+5],'Existing '.$status.' unchanged');
    }
    check($before[0]===$after[0],'API keys unchanged');
    check(!$pdo->inTransaction() && ApiKeySyncService::ownsSyncLock($pdo),'Transaction closed and lock retained');
    check($recover()===0,'Second recovery returns zero');
    check(snapshot($pdo)===$after && !$pdo->inTransaction(),'Second recovery preserves state');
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
echo "\nPassed: $passed\nFailed: $failed\nResult: ".($failed===0 && $passed===31?'OK':'FAILED').PHP_EOL;
exit($failed===0 && $passed===31?0:1);
