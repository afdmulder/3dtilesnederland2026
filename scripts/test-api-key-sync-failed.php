<?php
declare(strict_types=1);

//--------------------------------------------------
// Isolated synchronization failure tests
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
$worker = 'failure-test';
$secret = 'SYNTHETIC_SECRET_MUST_NOT_BE_EXPOSED';
$retry = new CloudflareKvHttpException($secret,503);
$mark = fn(int $id=1, string $owner='failure-test', ?Throwable $error=null) => ApiKeySyncService::markJobFailed($pdo,$id,$owner,$error ?? $retry);
try {
    //--------------------------------------------------
    // Shadow tables before invoking any mutation
    //--------------------------------------------------
    $pdo->exec('CREATE TEMPORARY TABLE api_keys (id BIGINT UNSIGNED PRIMARY KEY, sync_version BIGINT UNSIGNED NOT NULL, synced_version BIGINT UNSIGNED NOT NULL, last_synced_at DATETIME NULL) ENGINE=InnoDB');
    $temporary[] = 'api_keys';
    $pdo->exec('CREATE TEMPORARY TABLE sync_failure_template LIKE api_key_sync_queue');
    $temporary[] = 'sync_failure_template';
    $pdo->exec('CREATE TEMPORARY TABLE api_key_sync_queue LIKE sync_failure_template');
    $temporary[] = 'api_key_sync_queue';
    $pdo->exec("INSERT INTO api_keys VALUES (1,8,5,'2026-01-01 00:00:00')");
    $pdo->exec("INSERT INTO api_key_sync_queue (id,api_key_id,sync_version,status,attempts,locked_by,locked_at,last_error) VALUES (1,1,6,'processing',2,'failure-test',UTC_TIMESTAMP(),'Previous failure'),(3,1,7,'processing',0,'failure-test',UTC_TIMESTAMP(),NULL)");
    $pdo->exec("INSERT INTO api_key_sync_queue (id,api_key_id,sync_version,status) VALUES (2,1,8,'pending')");
    $before = snapshot($pdo);
    check(reject($mark,LogicException::class,'Synchronization lock is required.') && snapshot($pdo)===$before,'Failure registration requires lock');
    $locked = ApiKeySyncService::acquireSyncLock($pdo);
    check($locked,'Exclusive lock acquired');
    //--------------------------------------------------
    // Reject invalid requests without changing state
    //--------------------------------------------------
    foreach ([
        [0,$worker,InvalidArgumentException::class,'Invalid synchronization job ID.'],
        [-1,$worker,InvalidArgumentException::class,'Invalid synchronization job ID.'],
        [1,'bad worker',InvalidArgumentException::class,'Invalid synchronization worker ID.'],
        [99,$worker,DomainException::class,'Synchronization job not found.'],
        [1,'other',LogicException::class,'Synchronization job is not owned by worker.'],
        [2,$worker,LogicException::class,'Synchronization job is not owned by worker.'],
        [3,$worker,LogicException::class,'Invalid synchronization attempt count.'],
    ] as $i=>[$id,$owner,$class,$message]) {
        check(reject(fn()=>$mark($id,$owner),$class,$message),'Invalid request '.($i+1).' rejected');
        check(snapshot($pdo)===$before && !$pdo->inTransaction(),'Invalid request '.($i+1).' preserves state');
    }
    $pdo->beginTransaction();
    check(reject($mark,LogicException::class,'An independent transaction is required.') && $pdo->inTransaction(),'Caller transaction preserved');
    check(snapshot($pdo)===$before,'Caller transaction state unchanged');
    $pdo->rollBack();
    //--------------------------------------------------
    // Verify exact retry and terminal administration
    //--------------------------------------------------
    foreach ([
        [1,$retry,60,'Cloudflare HTTP error: 503'],
        [2,$retry,300,'Cloudflare HTTP error: 503'],
        [3,$retry,900,'Cloudflare HTTP error: 503'],
        [4,$retry,3600,'Cloudflare HTTP error: 503'],
        [5,$retry,null,'Cloudflare HTTP error: 503'],
        [6,$retry,null,'Cloudflare HTTP error: 503'],
        [1,new CloudflareKvHttpException($secret,401),null,'Cloudflare HTTP error: 401'],
        [2,new InvalidArgumentException($secret),null,'Invalid synchronization configuration.'],
    ] as $i=>[$attempts,$error,$delay,$message]) {
        $pdo->prepare("UPDATE api_key_sync_queue SET status='processing',attempts=?,locked_by='failure-test',locked_at=UTC_TIMESTAMP(),completed_at=NULL,last_error='Previous failure',next_attempt_at='2026-01-01 00:00:00' WHERE id=1")->execute([$attempts]);
        $before=snapshot($pdo);
        $start=$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        $mark(1,$worker,$error);
        $end=$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        $after=snapshot($pdo);
        $job=$before[1][0];
        $actual=$after[1][0];
        $job['status']=$delay===null?'failed':'pending';
        $job['locked_at']=$job['locked_by']=null;
        $job['last_error']=$message;
        $job['updated_at']=$actual['updated_at'];
        if ($delay===null) {
            $job['completed_at']=$actual['completed_at'];
            $timeOk=is_string($actual['completed_at']) && $actual['completed_at'] >= $start && $actual['completed_at'] <= $end;
        } else {
            $job['next_attempt_at']=$actual['next_attempt_at'];
            $utc=new DateTimeZone('UTC');
            $earliest=(new DateTimeImmutable($start,$utc))->modify('+'.$delay.' seconds')->format('Y-m-d H:i:s');
            $latest=(new DateTimeImmutable($end,$utc))->modify('+'.$delay.' seconds')->format('Y-m-d H:i:s');
            $timeOk=$actual['next_attempt_at'] >= $earliest && $actual['next_attempt_at'] <= $latest;
        }
        check($job===$actual,'Case '.($i+1).' exact queue administration and safe error');
        check($timeOk,'Case '.($i+1).' exact UTC timing');
        check($before[0]===$after[0] && array_slice($before[1],1)===array_slice($after[1],1) && !$pdo->inTransaction() && ApiKeySyncService::ownsSyncLock($pdo),'Case '.($i+1).' other records unchanged, transaction closed, lock retained');
        check(reject(fn()=>$mark(1,$worker,$error),LogicException::class,'Synchronization job is not owned by worker.') && snapshot($pdo)===$after,'Case '.($i+1).' duplicate registration rejected');
    }
    //--------------------------------------------------
    // Abort without changing queue administration
    //--------------------------------------------------
    $pdo->exec("UPDATE api_key_sync_queue SET status='processing',attempts=2,locked_by='failure-test',locked_at=UTC_TIMESTAMP(),completed_at=NULL WHERE id=1");
    $before=snapshot($pdo);
    foreach ([
        [new PDOException($secret),'Database operation failed.'],
        [new RuntimeException($secret,503),'Unexpected synchronization failure.'],
    ] as $i=>[$error,$message]) {
        check(reject(fn()=>$mark(1,$worker,$error),RuntimeException::class,$message),'Abort case '.($i+1).' safe exception');
        check(snapshot($pdo)===$before && !$pdo->inTransaction() && ApiKeySyncService::ownsSyncLock($pdo),'Abort case '.($i+1).' state unchanged and lock retained');
    }
    //--------------------------------------------------
    // Force UPDATE failure and verify rollback
    //--------------------------------------------------
    $pdo->exec("ALTER TABLE api_key_sync_queue ADD CONSTRAINT failure_test_update CHECK (status <> 'pending' OR attempts <> 2)");
    $before=snapshot($pdo);
    $rejected=false;
    try { $mark(); } catch (PDOException $e) { $rejected=(int)($e->errorInfo[1]??0)===4025; }
    check($rejected,'Retry UPDATE rejected by CHECK constraint');
    check(snapshot($pdo)===$before && !$pdo->inTransaction() && ApiKeySyncService::ownsSyncLock($pdo),'Failed UPDATE rolled back and lock retained');
    $pdo->exec('UPDATE api_key_sync_queue SET attempts=3 WHERE id=1');
    $mark();
    check(snapshot($pdo)[1][0]['status']==='pending' && !$pdo->inTransaction(),'Connection usable after rollback');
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
echo "\nPassed: $passed\nFailed: $failed\nResult: ".($failed===0 && $passed===61?'OK':'FAILED').PHP_EOL;
exit($failed===0 && $passed===61?0:1);
