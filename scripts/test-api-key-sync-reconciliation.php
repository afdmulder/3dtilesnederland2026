<?php
declare(strict_types=1);

//--------------------------------------------------
// Isolated reconciliation tests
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
$inspect = ['api_key_id'=>1,'sync_version'=>7,'status'=>'missing','differences'=>[]];
$schedule = fn(array $i) => ApiKeySyncService::scheduleReconciliation($pdo,$i);
try {
    check(reject(fn()=>$schedule($inspect),LogicException::class,'Synchronization lock is required.'),'Lock required');
    $locked=ApiKeySyncService::acquireSyncLock($pdo);
    check($locked,'Exclusive lock acquired');
    $pdo->exec('CREATE TEMPORARY TABLE api_keys (id BIGINT UNSIGNED PRIMARY KEY, sync_version BIGINT UNSIGNED NOT NULL, synced_version BIGINT UNSIGNED NOT NULL, last_synced_at DATETIME NULL) ENGINE=InnoDB');
    $temporary[]='api_keys';
    $pdo->exec('CREATE TEMPORARY TABLE sync_reconcile_template LIKE api_key_sync_queue');
    $temporary[]='sync_reconcile_template';
    $pdo->exec('CREATE TEMPORARY TABLE api_key_sync_queue LIKE sync_reconcile_template');
    $temporary[]='api_key_sync_queue';
    $pdo->exec("INSERT INTO api_keys VALUES (1,7,7,'2000-01-01 00:00:00'),(2,3,2,NULL)");
    $pdo->exec("INSERT INTO api_key_sync_queue (api_key_id,sync_version,status) VALUES (2,3,'pending'),(1,6,'completed')");
    $before=snapshot($pdo);
    $pdo->beginTransaction();
    check(reject(fn()=>$schedule($inspect),LogicException::class,'An independent transaction is required.') && $pdo->inTransaction(),'Caller transaction preserved');
    $pdo->rollBack();
    foreach ([['api_key_id'=>0],['api_key_id'=>'1'],['sync_version'=>0],['sync_version'=>'7'],['status'=>'invalid'],['status'=>null]] as $n=>$change) {
        check(reject(fn()=>$schedule(array_replace($inspect,$change)),InvalidArgumentException::class,'Invalid synchronization inspection.'),'Invalid inspection '.($n+1));
        check(snapshot($pdo)===$before && !$pdo->inTransaction(),'Invalid inspection preserves state '.($n+1));
    }
    check(reject(fn()=>$schedule(array_replace($inspect,['api_key_id'=>99])),DomainException::class,'API key not found.'),'Unknown key rejected');
    check(snapshot($pdo)===$before && !$pdo->inTransaction(),'Unknown key preserves state');
    $verifySkip=function(array $i,string $status,int $version=7) use ($pdo,$schedule) {
        $before=snapshot($pdo);
        check($schedule($i)===['api_key_id'=>1,'sync_version'=>$version,'status'=>$status],$status.' exact result');
        check(snapshot($pdo)===$before && !$pdo->inTransaction() && ApiKeySyncService::ownsSyncLock($pdo),$status.' preserves state and lock');
    };
    $verifySkip(array_replace($inspect,['status'=>'synchronized']),'unchanged');
    $verifySkip(array_replace($inspect,['sync_version'=>6]),'stale');
    foreach (['pending'=>'already_pending','processing'=>'already_processing','failed'=>'blocked'] as $job=>$status) {
        $pdo->prepare('INSERT INTO api_key_sync_queue (api_key_id,sync_version,status) VALUES (1,7,?)')->execute([$job]);
        $verifySkip($inspect,$status);
        $pdo->exec('DELETE FROM api_key_sync_queue WHERE api_key_id=1 AND sync_version=7');
    }
    $pdo->exec("INSERT INTO api_key_sync_queue (api_key_id,sync_version,status) VALUES (1,7,'completed')");
    $pdo->exec('UPDATE api_keys SET last_synced_at=UTC_TIMESTAMP() WHERE id=1');
    $verifySkip($inspect,'deferred');
    $pdo->exec("UPDATE api_keys SET last_synced_at='2000-01-01 00:00:00',synced_version=6 WHERE id=1");
    $before=snapshot($pdo);
    check(reject(fn()=>$schedule($inspect),LogicException::class,'Invalid completed synchronization state.'),'Inconsistent completed job rejected');
    check(snapshot($pdo)===$before && !$pdo->inTransaction(),'Inconsistent completed job preserves state');
    $pdo->exec('UPDATE api_keys SET synced_version=8 WHERE id=1');
    $before=snapshot($pdo);
    check(reject(fn()=>$schedule($inspect),LogicException::class,'Invalid synchronization version state.'),'Invalid version rejected');
    check(snapshot($pdo)===$before && !$pdo->inTransaction(),'Invalid version preserves state');
    $pdo->exec('UPDATE api_keys SET synced_version=7 WHERE id=1');
    $pdo->exec("UPDATE api_key_sync_queue SET status='superseded' WHERE api_key_id=1 AND sync_version=7");
    $before=snapshot($pdo);
    check(reject(fn()=>$schedule($inspect),LogicException::class,'Invalid reconciliation queue state.'),'Superseded current job rejected');
    check(snapshot($pdo)===$before && !$pdo->inTransaction(),'Superseded job preserves state');
    foreach ([['missing',true],['different',true],['missing',false]] as [$status,$completed]) {
        $pdo->exec('DELETE FROM api_key_sync_queue WHERE api_key_id=1 AND sync_version>=7');
        $pdo->exec('UPDATE api_keys SET sync_version=7 WHERE id=1');
        if ($completed) $pdo->exec("INSERT INTO api_key_sync_queue (api_key_id,sync_version,status) VALUES (1,7,'completed')");
        $before=snapshot($pdo);
        $start=$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        $i=array_replace($inspect,['status'=>$status,'differences'=>$status==='different'?['active']:[]]);
        check($schedule($i)===['api_key_id'=>1,'sync_version'=>8,'status'=>'scheduled'],'Scheduled '.$status.' completed='.(int)$completed);
        $end=$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        $after=snapshot($pdo);
        $expected=$before[0]; $expected[0]['sync_version']=$after[0][0]['sync_version'];
        check($expected===$after[0] && (int)$after[0][0]['sync_version']===8,'Exact key state');
        $job=array_pop($after[1]);
        check($after[1]===$before[1] && (int)$job['api_key_id']===1 && (int)$job['sync_version']===8 && $job['status']==='pending' && (int)$job['attempts']===0 && $job['locked_at']===null && $job['locked_by']===null && $job['completed_at']===null && $job['last_error']===null && $job['next_attempt_at'] >= $start && $job['next_attempt_at'] <= $end,'Exact new job and existing jobs preserved');
        check(!$pdo->inTransaction() && ApiKeySyncService::ownsSyncLock($pdo),'Transaction closed and lock retained');
        $verifySkip($i,'stale',8);
    }
    $pdo->exec('DELETE FROM api_key_sync_queue WHERE api_key_id=1 AND sync_version>=7');
    $pdo->exec('UPDATE api_keys SET sync_version=7 WHERE id=1');
    $pdo->exec("ALTER TABLE api_key_sync_queue ADD CONSTRAINT reconciliation_test_failure CHECK (sync_version <> 8 OR status <> 'pending')");
    $before=snapshot($pdo);
    $rejected=false;
    try { $schedule($inspect); } catch (PDOException $e) { $rejected=(int)($e->errorInfo[1]??0)===4025; }
    check($rejected,'INSERT rejected by CHECK constraint');
    check(snapshot($pdo)===$before && !$pdo->inTransaction() && ApiKeySyncService::ownsSyncLock($pdo),'Version update rolled back and lock retained');
    $pdo->exec('ALTER TABLE api_key_sync_queue DROP CONSTRAINT reconciliation_test_failure');
    check($schedule($inspect)['status']==='scheduled','Connection usable after rollback');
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
