<?php
declare(strict_types=1);

//--------------------------------------------------
// Isolated inspection and supersede tests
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
$worker = 'supersede-test';
$inspect = fn(int $id=1, string $owner='supersede-test') => ApiKeySyncService::inspectClaimedJob($pdo,$id,$owner);
$mark = fn(int $id=1, string $owner='supersede-test') => ApiKeySyncService::markJobSuperseded($pdo,$id,$owner);
try {
    check(reject($inspect,LogicException::class,'Synchronization lock is required.'),'Inspection requires lock');
    check(reject($mark,LogicException::class,'Synchronization lock is required.'),'Supersede requires lock');
    $locked = ApiKeySyncService::acquireSyncLock($pdo);
    check($locked,'Exclusive lock acquired');
    //--------------------------------------------------
    // Shadow both tables on this connection only.
    // Minimal key schema contains only inspected fields.
    //--------------------------------------------------
    $pdo->exec('CREATE TEMPORARY TABLE api_keys (id BIGINT UNSIGNED PRIMARY KEY, sync_version BIGINT UNSIGNED NOT NULL, synced_version BIGINT UNSIGNED NOT NULL, last_synced_at DATETIME NULL) ENGINE=InnoDB');
    $temporary[] = 'api_keys';
    $pdo->exec('CREATE TEMPORARY TABLE sync_supersede_template LIKE api_key_sync_queue');
    $temporary[] = 'sync_supersede_template';
    $pdo->exec('CREATE TEMPORARY TABLE api_key_sync_queue LIKE sync_supersede_template');
    $temporary[] = 'api_key_sync_queue';
    $pdo->exec("INSERT INTO api_keys VALUES (1,6,2,'2026-01-01 00:00:00')");
    $pdo->exec("INSERT INTO api_key_sync_queue (id,api_key_id,sync_version,status,attempts,locked_by,locked_at,last_error) VALUES (1,1,3,'processing',2,'supersede-test',UTC_TIMESTAMP(),'Previous failure')");
    $pdo->exec("INSERT INTO api_key_sync_queue (id,api_key_id,sync_version,status,next_attempt_at) VALUES (2,1,6,'pending',UTC_TIMESTAMP()+INTERVAL 1 DAY)");
    foreach ([$inspect,$mark] as $i=>$fn) {
        $label = $i===0?'Inspection':'Supersede';
        check(reject(fn()=>$fn(0),InvalidArgumentException::class,'Invalid synchronization job ID.'),$label.' rejects invalid ID');
        check(reject(fn()=>$fn(1,'bad worker'),InvalidArgumentException::class,'Invalid synchronization worker ID.'),$label.' rejects invalid worker');
        check(reject(fn()=>$fn(99),DomainException::class,'Synchronization job not found.'),$label.' rejects missing job');
        check(reject(fn()=>$fn(1,'other'),LogicException::class,'Synchronization job is not owned by worker.'),$label.' rejects foreign worker');
        check(reject(fn()=>$fn(2),LogicException::class,'Synchronization job is not owned by worker.'),$label.' rejects pending job');
        check(!$pdo->inTransaction(),$label.' closes failed transaction');
        $pdo->beginTransaction();
        check(reject($fn,LogicException::class,'An independent transaction is required.') && $pdo->inTransaction(),$label.' preserves caller transaction');
        $pdo->rollBack();
    }
    //--------------------------------------------------
    // Exercise decisions without modifying real data
    //--------------------------------------------------
    $cases = [
        [3,6,2,'pending','superseded','newer_version_pending'],
        [3,6,6,'completed','superseded','already_synchronized'],
        [6,6,6,null,'superseded','already_synchronized'],
        [6,6,5,null,'synchronize','current_version'],
        [7,6,5,null,'inconsistent','invalid_version_state'],
        [3,6,7,null,'inconsistent','invalid_version_state'],
        [0,6,0,null,'inconsistent','invalid_version_state'],
        [3,6,2,null,'inconsistent','replacement_not_pending'],
        [3,6,2,'failed','inconsistent','replacement_not_pending'],
        [3,6,2,'processing','inconsistent','replacement_not_pending'],
        [3,6,2,'completed','inconsistent','replacement_not_pending'],
        [3,6,2,'superseded','inconsistent','replacement_not_pending'],
    ];
    foreach ($cases as $i=>[$job,$current,$synced,$replacement,$decision,$reason]) {
        $pdo->exec('DELETE FROM api_key_sync_queue WHERE id=2');
        $pdo->prepare('UPDATE api_keys SET sync_version=?,synced_version=? WHERE id=1')->execute([$current,$synced]);
        $pdo->prepare('UPDATE api_key_sync_queue SET sync_version=? WHERE id=1')->execute([$job]);
        if ($replacement!==null) {
            $pdo->prepare('INSERT INTO api_key_sync_queue (id,api_key_id,sync_version,status,next_attempt_at) VALUES (2,1,?,?,UTC_TIMESTAMP()+INTERVAL 1 DAY)')->execute([$current,$replacement]);
        }
        $before=snapshot($pdo);
        $expected=['id'=>1,'api_key_id'=>1,'job_version'=>$job,'current_version'=>$current,'synced_version'=>$synced,'decision'=>$decision,'reason'=>$reason];
        $label='Case '.($i+1).' '.$reason;
        check($inspect()===$expected,$label.' exact decision');
        check(snapshot($pdo)===$before && !$pdo->inTransaction(),$label.' inspection read-only');
        if ($decision!=='superseded') {
            check(reject($mark,LogicException::class,'Synchronization job cannot be superseded.'),$label.' supersede rejected');
            check(snapshot($pdo)===$before && !$pdo->inTransaction(),$label.' rollback preserves state');
        } else {
            $mark();
            $after=snapshot($pdo);
            $expectedRow=$before[1][0];
            $expectedRow['status']='superseded';
            $expectedRow['locked_at']=$expectedRow['locked_by']=$expectedRow['last_error']=null;
            $expectedRow['completed_at']=$after[1][0]['completed_at'];
            $expectedRow['updated_at']=$after[1][0]['updated_at'];
            check($after[1][0]===$expectedRow && $expectedRow['completed_at']!==null,$label.' exact status administration');
            check($after[0]===$before[0] && array_slice($after[1],1)===array_slice($before[1],1) && !$pdo->inTransaction(),$label.' key and replacement unchanged');
            check(reject($mark,LogicException::class,'Synchronization job is not owned by worker.'),$label.' duplicate supersede rejected');
            $pdo->exec("UPDATE api_key_sync_queue SET status='processing',locked_by='supersede-test',locked_at=UTC_TIMESTAMP(),completed_at=NULL,last_error='Previous failure' WHERE id=1");
        }
    }
    //--------------------------------------------------
    // Recheck a previously valid decision after a change
    //--------------------------------------------------
    $pdo->exec("UPDATE api_key_sync_queue SET status='pending' WHERE id=2");
    check($inspect()['decision']==='superseded','Initial decision permits supersede');
    $pdo->exec("UPDATE api_key_sync_queue SET status='failed' WHERE id=2");
    $before=snapshot($pdo);
    check(reject($mark,LogicException::class,'Synchronization job cannot be superseded.'),'Changed replacement rechecked');
    check(snapshot($pdo)===$before && !$pdo->inTransaction(),'Changed replacement leaves state unchanged');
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
