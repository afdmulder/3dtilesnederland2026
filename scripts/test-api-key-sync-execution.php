<?php
declare(strict_types=1);

//--------------------------------------------------
// Isolated execution tests: no network requests
//--------------------------------------------------
if (PHP_SAPI !== 'cli' || getenv('MIGRATION_ENV') !== 'local') { exit(1); }
ini_set('zend.exception_ignore_args', '1');
require_once __DIR__.'/../config/database.php';
$pdo=database_pdo();
if (getenv('APP_ENV')!=='local' || $pdo->query('SELECT DATABASE()')->fetchColumn()!=='u310942610_3dtiles_local' || $pdo->getAttribute(PDO::ATTR_PERSISTENT)) { throw new RuntimeException('Invalid test connection.'); }
$passed=$failed=0; $locked=false; $tables=[];
function check(bool $ok,string $label): void {
    global $passed;
    if (!$ok) { throw new RuntimeException('Assertion failed: '.$label); }
    ++$passed; echo '[PASS] '.$label.PHP_EOL;
}
function snapshot(PDO $pdo): array {
    return [$pdo->query('SELECT * FROM api_keys ORDER BY id')->fetchAll(),$pdo->query('SELECT * FROM api_key_sync_queue ORDER BY id')->fetchAll()];
}
//--------------------------------------------------
// Load unchanged service source in an isolated directory
//--------------------------------------------------
$dir=sys_get_temp_dir().'/sync-execution-'.bin2hex(random_bytes(12));
if (!mkdir($dir,0700)) { throw new RuntimeException('Cannot create test directory.'); }
try {
    $lib=__DIR__.'/../lib/';
    foreach (['ApiKeySyncService.php','ApiKeyRuntime.php','SubscriptionService.php','OriginValidator.php'] as $file) {
        if (!copy($lib.$file,$dir.'/'.$file)) { throw new RuntimeException('Cannot copy test source.'); }
    }
    $stub= <<<'STUB'
<?php
final class CloudflareKvHttpException extends RuntimeException {}
final class CloudflareKvTransportException extends RuntimeException {}
final class CloudflareKvService {
    public ?Throwable $failure=null;
    public array $writes=[];
    public int $calls=0;
    public function put(string $key,array $payload): void {
        ++$this->calls;
        if ($this->failure!==null) { throw $this->failure; }
        $this->writes[]=[$key,$payload];
    }
}
STUB;
    if (class_exists('CloudflareKvService',false) || class_exists('ApiKeySyncService',false)) { throw new RuntimeException('Service already loaded.'); }
    if (file_put_contents($dir.'/CloudflareKvService.php',$stub)!==strlen($stub)) { throw new RuntimeException('Cannot write test double.'); }
    require_once $dir.'/ApiKeySyncService.php';
    $kv=new CloudflareKvService();
    $locked=ApiKeySyncService::acquireSyncLock($pdo); check($locked,'Exclusive lock acquired');
    $pdo->exec('CREATE TEMPORARY TABLE api_keys (id BIGINT UNSIGNED PRIMARY KEY, uuid VARCHAR(36), account_id BIGINT UNSIGNED, key_hash CHAR(64), status VARCHAR(20), expires_at DATETIME NULL, sync_version BIGINT UNSIGNED, synced_version BIGINT UNSIGNED, last_synced_at DATETIME NULL) ENGINE=InnoDB'); $tables[]='api_keys';
    $pdo->exec('CREATE TEMPORARY TABLE sync_execution_template LIKE api_key_sync_queue'); $tables[]='sync_execution_template';
    $pdo->exec('CREATE TEMPORARY TABLE api_key_sync_queue LIKE sync_execution_template'); $tables[]='api_key_sync_queue';
    $pdo->exec("INSERT INTO api_keys VALUES (1,'00000000-0000-4000-8000-000000000001',1,REPEAT('a',64),'inactive',NULL,6,5,NULL)");
    $pdo->exec("INSERT INTO api_key_sync_queue (id,api_key_id,sync_version,status,attempts,locked_by,locked_at) VALUES (1,1,6,'processing',1,'execution-test',UTC_TIMESTAMP())");
    $execute=fn()=>ApiKeySyncService::executeClaimedJob($pdo,$kv,1,'execution-test');
    $reset=function(int $attempts) use ($pdo): void {
        $pdo->prepare("UPDATE api_key_sync_queue SET status='processing',attempts=?,locked_by='execution-test',locked_at=UTC_TIMESTAMP(),completed_at=NULL,last_error=NULL,next_attempt_at=UTC_TIMESTAMP() WHERE id=1")->execute([$attempts]);
    };
    foreach ([[new CloudflareKvHttpException('synthetic secret',503),1,'pending','Cloudflare HTTP error: 503'],[new CloudflareKvHttpException('synthetic secret',403),1,'failed','Cloudflare HTTP error: 403'],[new CloudflareKvTransportException('synthetic secret',28),5,'failed','Cloudflare transport error: 28']] as $i=>[$failure,$attempts,$status,$message]) {
        $reset($attempts); $kv->failure=$failure; $before=snapshot($pdo); $calls=$kv->calls;
        check($execute()===['job_id'=>1,'status'=>'unsuccessful'],'Failure '.($i+1).' exact result');
        $after=snapshot($pdo); $row=$after[1][0];
        check($row['status']===$status && $row['last_error']===$message && (int)$row['attempts']===$attempts && $row['locked_by']===null && $row['locked_at']===null,'Failure '.($i+1).' queue state');
        check($after[0]===$before[0] && $kv->calls===$calls+1 && !$pdo->inTransaction() && ApiKeySyncService::ownsSyncLock($pdo),'Failure '.($i+1).' key unchanged and lock retained');
    }
    $reset(1); $kv->failure=new RuntimeException('synthetic secret'); $before=snapshot($pdo); $ok=false;
    try { $execute(); } catch (RuntimeException $e) { $ok=$e->getMessage()==='Unexpected synchronization failure.'; }
    check($ok,'Unexpected failure aborts safely');
    check(snapshot($pdo)===$before && !$pdo->inTransaction(),'Abort preserves state');
    $kv->failure=null;
    $pdo->exec("ALTER TABLE api_key_sync_queue ADD CONSTRAINT execution_failure CHECK (status <> 'completed' OR attempts <> 1)");
    $before=snapshot($pdo); $writes=count($kv->writes); $ok=false;
    try { $execute(); } catch (PDOException $e) { $ok=(int)($e->errorInfo[1]??0)===4025; }
    check($ok,'Completion SQL failure propagates');
    check(snapshot($pdo)===$before && count($kv->writes)===$writes+1 && !$pdo->inTransaction(),'Successful simulated write followed by completion rollback');
    $reset(2);
    check($execute()===['job_id'=>1,'status'=>'synchronized','sync_version'=>6,'active'=>false],'Successful execution result');
    $after=snapshot($pdo);
    check((int)$after[0][0]['synced_version']===6 && $after[1][0]['status']==='completed','Successful completion state');
    $reset(2); $calls=$kv->calls;
    check($execute()===['job_id'=>1,'status'=>'superseded'],'Superseded execution result');
    check($kv->calls===$calls && snapshot($pdo)[1][0]['status']==='superseded','Superseded skips write');
    check(!$pdo->inTransaction() && ApiKeySyncService::ownsSyncLock($pdo),'Transaction closed and lock retained');
} catch (Throwable $e) {
    ++$failed; echo '[ERROR] '.get_class($e).' code='.$e->getCode().' line='.$e->getLine().PHP_EOL;
    if (str_starts_with($e->getMessage(),'Assertion failed: ')) { echo $e->getMessage().PHP_EOL; }
} finally {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    foreach (array_reverse($tables) as $table) { try { $pdo->exec('DROP TEMPORARY TABLE '.$table); check(true,'Temporary table removed: '.$table); } catch (Throwable $e) { ++$failed; } }
    if ($locked) { try { ApiKeySyncService::releaseSyncLock($pdo); check(!ApiKeySyncService::ownsSyncLock($pdo),'Exclusive lock released'); } catch (Throwable $e) { ++$failed; } }
    foreach (glob($dir.'/*.php') as $file) { if (!unlink($file)) { ++$failed; } }
    if (rmdir($dir)) { check(true,'Temporary source directory removed'); } else { ++$failed; }
}
echo "\nPassed: $passed\nFailed: $failed\nResult: ".($failed===0?'OK':'FAILED').PHP_EOL;
exit($failed===0?0:1);
