<?php

declare(strict_types=1);

//--------------------------------------------------
// Isolated synchronization queue claim tests
//--------------------------------------------------
if (PHP_SAPI !== 'cli' || getenv('MIGRATION_ENV') !== 'local') { exit(1); }
ini_set('zend.exception_ignore_args', '1');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/ApiKeySyncService.php';
$pdo = database_pdo();
if (getenv('APP_ENV') !== 'local' || $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'u310942610_3dtiles_local' || $pdo->getAttribute(PDO::ATTR_PERSISTENT)) { throw new RuntimeException('Invalid test connection.'); }
$passed = $failed = 0;
function check(bool $ok, string $label): void {
    global $passed, $failed;
    if ($ok) { ++$passed; } else { ++$failed; }
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$ok) { throw new RuntimeException('Assertion failed.'); }
}
function reject(callable $fn, string $class, string $message): bool {
    try { $fn(); } catch (Throwable $e) { return get_class($e) === $class && $e->getMessage() === $message; }
    return false;
}
function row(PDO $pdo, int $id): array {
    $s=$pdo->prepare('SELECT * FROM api_key_sync_queue WHERE id=?'); $s->execute([$id]);
    return $s->fetch(PDO::FETCH_ASSOC);
}
$locked = $temporary = false;
$worker = 'claim-test-' . bin2hex(random_bytes(12));
try {
    check(reject(fn()=>ApiKeySyncService::claimNextJob($pdo,$worker),LogicException::class,'Synchronization lock is required.'),'Claim without lock rejected');
    $locked=ApiKeySyncService::acquireSyncLock($pdo);
    check($locked,'Exclusive lock acquired');
    //--------------------------------------------------
    // Shadow the real queue on this connection only.
    // CREATE LIKE copies columns and indexes, not foreign keys.
    //--------------------------------------------------
    //--------------------------------------------------
    // Create temporary queue using an intermediate name
    //--------------------------------------------------

    $pdo->exec(
        'CREATE TEMPORARY TABLE sync_claim_template
        LIKE api_key_sync_queue'
    );

    try {

        $pdo->exec(
            'CREATE TEMPORARY TABLE api_key_sync_queue
            LIKE sync_claim_template'
        );

        $temporary = true;

    } finally {

        $pdo->exec(
            'DROP TEMPORARY TABLE sync_claim_template'
        );
    }
    check(ApiKeySyncService::claimNextJob($pdo,$worker)===null,'Empty queue returns null');
    check(!$pdo->inTransaction(),'Empty claim closes transaction');
    foreach (['',str_repeat('a',101),'invalid worker','é'] as $i=>$bad) {
        check(reject(fn()=>ApiKeySyncService::claimNextJob($pdo,$bad),InvalidArgumentException::class,'Invalid synchronization worker ID.'),'Invalid worker ID '.($i+1).' rejected');
    }
    $pdo->beginTransaction();
    check(reject(fn()=>ApiKeySyncService::claimNextJob($pdo,$worker),LogicException::class,'An independent transaction is required.'),'Existing transaction rejected');
    check($pdo->inTransaction(),'Caller transaction preserved');
    $pdo->rollBack();
    //--------------------------------------------------
    // Seed temporary queue with all statuses and due times
    //--------------------------------------------------
    $pdo->exec("INSERT INTO api_key_sync_queue (id,api_key_id,sync_version,status,attempts,next_attempt_at) VALUES
      (1,1,1,'pending',2,UTC_TIMESTAMP()-INTERVAL 1 DAY),
      (2,1,2,'pending',0,UTC_TIMESTAMP()-INTERVAL 2 DAY),
      (3,1,3,'pending',0,UTC_TIMESTAMP()-INTERVAL 2 DAY),
      (4,1,4,'pending',0,UTC_TIMESTAMP()+INTERVAL 1 DAY),
      (5,1,5,'processing',1,UTC_TIMESTAMP()-INTERVAL 3 DAY),
      (6,1,6,'completed',1,UTC_TIMESTAMP()-INTERVAL 3 DAY),
      (7,1,7,'failed',3,UTC_TIMESTAMP()-INTERVAL 3 DAY),
      (8,1,8,'superseded',0,UTC_TIMESTAMP()-INTERVAL 3 DAY)");
    $excluded=[]; foreach(range(4,8) as $id) { $excluded[$id]=row($pdo,$id); }
    $maxWorker=str_repeat('a',100);
    foreach ([2,3,1] as $id) {
        $before=row($pdo,$id);
        $start=$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        $result=ApiKeySyncService::claimNextJob($pdo,$maxWorker);
        $end=$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        check($result===['id'=>$id,'api_key_id'=>1,'sync_version'=>$id,'attempts'=>(int)$before['attempts']+1,'status'=>'processing','locked_by'=>$maxWorker],'Job '.$id.': exact result and selection order');
        $after=row($pdo,$id);
        check($after['status']==='processing' && (int)$after['attempts']===(int)$before['attempts']+1,'Job '.$id.': status and attempts');
        check($after['locked_by']===$maxWorker && $after['locked_at'] >= $start && $after['locked_at'] <= $end,'Job '.$id.': worker and UTC lock time');
        foreach (['status','attempts','locked_at','locked_by','updated_at'] as $field) { unset($before[$field],$after[$field]); }
        check($before===$after,'Job '.$id.': other fields unchanged');
        check(!$pdo->inTransaction(),'Job '.$id.': transaction closed');
    }
    check(ApiKeySyncService::claimNextJob($pdo,$worker)===null,'No duplicate or excluded claim');
    foreach ($excluded as $id=>$before) { check(row($pdo,$id)===$before,'Excluded job '.$id.' unchanged'); }
    //--------------------------------------------------
    // Force an UPDATE failure using a temporary CHECK constraint
    //--------------------------------------------------
    $pdo->exec("ALTER TABLE api_key_sync_queue ADD CONSTRAINT claim_test_failure CHECK (attempts <= 10)");
    $pdo->exec("INSERT INTO api_key_sync_queue (id,api_key_id,sync_version,status,attempts,next_attempt_at) VALUES (9,1,9,'pending',10,UTC_TIMESTAMP()-INTERVAL 1 DAY)");
    $before=row($pdo,9);
    $rejected=false;
    try { ApiKeySyncService::claimNextJob($pdo,$worker); }
    catch (PDOException $e) { $rejected=(int)($e->errorInfo[1]??0)===4025; }
    check($rejected,'Claim UPDATE rejected by CHECK constraint');
    check(!$pdo->inTransaction(),'Failed claim transaction rolled back');
    check(row($pdo,9)===$before,'Failed claim leaves job unchanged');
    $pdo->exec('UPDATE api_key_sync_queue SET attempts=0 WHERE id=9');
    check(ApiKeySyncService::claimNextJob($pdo,$worker)['id']===9,'Connection usable after failed claim');
} catch (Throwable $e) {
    ++$failed; echo '[ERROR] '.get_class($e).' code='.$e->getCode().' line='.$e->getLine().PHP_EOL;
} finally {
    try {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        if ($temporary) { $pdo->exec('DROP TEMPORARY TABLE api_key_sync_queue'); check(true,'Temporary queue removed'); }
    } catch (Throwable $e) { ++$failed; echo '[ERROR] Temporary queue cleanup failed.'.PHP_EOL; }
    try {
        if ($locked) { ApiKeySyncService::releaseSyncLock($pdo); check(!ApiKeySyncService::ownsSyncLock($pdo),'Exclusive lock released'); }
    } catch (Throwable $e) { ++$failed; echo '[ERROR] Lock cleanup failed.'.PHP_EOL; }
}
echo "\nPassed: $passed\nFailed: $failed\nResult: ".($failed===0?'OK':'FAILED').PHP_EOL;
exit($failed===0?0:1);
