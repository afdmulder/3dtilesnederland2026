<?php
declare(strict_types=1);

//--------------------------------------------------
// Require CLI and explicit LOCAL database
//--------------------------------------------------
if (PHP_SAPI !== 'cli' || getenv('MIGRATION_ENV') !== 'local') { exit(1); }
ini_set('zend.exception_ignore_args', '1');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/Uuid.php';
require_once __DIR__ . '/../lib/ApiKeySyncService.php';
$pdo = database_pdo();
if (getenv('APP_ENV') !== 'local' || $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'u310942610_3dtiles_local') { throw new RuntimeException('LOCAL database required.'); }
$passed = $failed = 0;
function check(bool $ok, string $label): void {
    global $passed, $failed;
    if (!$ok) { echo '[FAIL] '.$label.PHP_EOL; throw new RuntimeException('Assertion failed.'); }
    ++$passed; echo '[PASS] '.$label.PHP_EOL;
}
function run(PDO $pdo, string $sql, array $args = []): PDOStatement {
    $s = $pdo->prepare($sql); $s->execute($args); return $s;
}
function expect(callable $fn, string $class, string $label): void {
    try { $fn(); check(false, $label); }
    catch (Throwable $e) { if (!$e instanceof $class) { throw $e; } check(true, $label); }
}
function iso(string $date): string { return str_replace(' ', 'T', $date) . 'Z'; }
function denied(PDO $pdo, int $key, string $label): void {
    $p = ApiKeySyncService::buildEffectiveConfiguration($pdo, $key)['payload'];
    check($p['active'] === false, $label . ': inactive');
    check($p['allowed_origins'] === [] && $p['allowed_datasets'] === [], $label . ': empty rights');
    check(!$pdo->inTransaction(), $label . ': transaction closed');
}
//--------------------------------------------------
// Poll KV reads without retrying writes
//--------------------------------------------------
function awaitValue(CloudflareKvService $kv, string $hash, ?array $expected): bool {
    $deadline = hrtime(true) + 180_000_000_000;
    do {
        if ($kv->get($hash) === $expected) { return true; }
        if (hrtime(true) >= $deadline) { return false; }
        sleep(5);
    } while (true);
}
$kv = new CloudflareKvService();
$owned = false;
$locked = $temporary = false;
$hash = '';

//--------------------------------------------------
// Create isolated committed fixtures
//--------------------------------------------------
$tag = 'sync_test_' . bin2hex(random_bytes(12));
$u = $a = $k = $plan = 0; $datasets = []; $committed = false;
try {
    check(ApiKeySyncService::acquireSyncLock($pdo),'Exclusive lock acquired');
    $locked=true;
    $pdo->exec('CREATE TEMPORARY TABLE sync_integral_template LIKE api_key_sync_queue');
    try {
        $pdo->exec('CREATE TEMPORARY TABLE api_key_sync_queue LIKE sync_integral_template');
        $temporary=true;
    } finally {
        $pdo->exec('DROP TEMPORARY TABLE sync_integral_template');
    }
    check((int)$pdo->query('SELECT COUNT(*) FROM api_key_sync_queue')->fetchColumn()===0,'Isolated queue empty');
    $pdo->beginTransaction();
    run($pdo, "INSERT INTO subscription_plans (code,name,api_access_enabled,max_api_keys,max_origins_per_key) VALUES (?, ?,1,5,10)", [$tag,'{"en":"Sync test"}']);
    $plan = (int)$pdo->lastInsertId();
    run($pdo,"INSERT INTO users (uuid,email,status,email_verified_at,session_version) VALUES (?,?,'active',UTC_TIMESTAMP(),1)",[Uuid::v4(),$tag.'@example.invalid']);
    $u = (int)$pdo->lastInsertId();
    run($pdo,"INSERT INTO accounts (uuid,name,account_type,status) VALUES (?,?,'personal','active')",[Uuid::v4(),$tag]);
    $a = (int)$pdo->lastInsertId();
    run($pdo,"INSERT INTO account_members (account_id,user_id,role) VALUES (?,?,'owner')",[$a,$u]);
    $now = new DateTimeImmutable((string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn(),new DateTimeZone('UTC'));
    $past=$now->modify('-2 days')->format('Y-m-d H:i:s'); $end=$now->modify('+30 days')->format('Y-m-d H:i:s'); $early=$now->modify('+5 days')->format('Y-m-d H:i:s'); $late=$now->modify('+60 days')->format('Y-m-d H:i:s');
    run($pdo,"INSERT INTO account_subscriptions (account_id,subscription_plan_id,status,current_period_start,current_period_end) VALUES (?,?,'active',?,?)",[$a,$plan,$past,$end]);
    $uuid=Uuid::v4(); $hash=hash('sha256',random_bytes(32));
    run($pdo,"INSERT INTO api_keys (uuid,account_id,created_by_user_id,name,key_hash,key_prefix,status,sync_version) VALUES (?,?,?,?,?,?,'active',7)",[$uuid,$a,$u,$tag,$hash,substr($hash,0,8)]);
    $k=(int)$pdo->lastInsertId();
    run($pdo,"INSERT INTO api_key_sync_queue (api_key_id,sync_version,status,next_attempt_at) VALUES (?,7,'pending',UTC_TIMESTAMP())",[$k]);
    foreach ([['z','active','published',true,true],['a','active','published',true,true],['draft','draft','published',true,true],['unpublished','active','draft',true,true],['unentitled','active','published',false,true],['unassigned','active','published',true,false],['missing','active',null,true,true],['inactive','inactive','published',true,true],['archived','archived','published',true,true]] as [$suffix,$status,$vs,$entitled,$assigned]) {
        $code=$tag.'_'.$suffix;
        run($pdo,'INSERT INTO datasets (uuid,code,name,status) VALUES (?,?,?,?)',[Uuid::v4(),$code,'{"en":"Sync test"}',$status]);
        $d=(int)$pdo->lastInsertId(); $datasets[]=$d;
        if ($vs !== null) {
            run($pdo,'INSERT INTO dataset_versions (uuid,dataset_id,version,storage_prefix,status) VALUES (?,?,?,?,?)',[Uuid::v4(),$d,'1',$code.'/current',$vs]);
            run($pdo,'UPDATE datasets SET current_version_id=? WHERE id=?',[(int)$pdo->lastInsertId(),$d]);
        }
        if ($entitled) { run($pdo,'INSERT INTO subscription_plan_datasets (subscription_plan_id,dataset_id) VALUES (?,?)',[$plan,$d]); }
        if ($assigned) { run($pdo,'INSERT INTO api_key_datasets (api_key_id,dataset_id) VALUES (?,?)',[$k,$d]); }
    }
    $pdo->commit(); $committed=true;
    echo 'Fixture tag: '.$tag.PHP_EOL;
    if ($kv->get($hash) !== null) { throw new RuntimeException('Temporary KV key already exists.'); }
    check(true,'Temporary KV key absent');
    echo 'Temporary KV hash: '.$hash.PHP_EOL;
    $owned=true;
    //--------------------------------------------------
    // Effective configuration and read-only behavior
    //--------------------------------------------------
    $snapshot = static function () use ($pdo,$k): array {
        return array_map(fn($sql)=>run($pdo,$sql,[$k])->fetchAll(PDO::FETCH_ASSOC),[
            'SELECT * FROM api_keys WHERE id=?', 'SELECT * FROM api_key_sync_queue WHERE api_key_id=? ORDER BY id', 'SELECT * FROM api_key_origins WHERE api_key_id=? ORDER BY id', 'SELECT * FROM api_key_datasets WHERE api_key_id=? ORDER BY dataset_id']);
    };
    //--------------------------------------------------
    // Compare independent expected payloads with KV
    //--------------------------------------------------
    $expected=['account_id'=>$a,'api_key_id'=>$uuid,'sync_version'=>7,'active'=>true,'allowed_origins'=>[],'allowed_datasets'=>[$tag.'_a',$tag.'_z'],'expires_at'=>iso($end)];
    //--------------------------------------------------
    // Execute only isolated fixture jobs
    //--------------------------------------------------
    $worker='integration-'.$tag;
    $process = static function (int $version, bool $skip, array $expected) use ($pdo,$kv,$k,$hash,$worker): void {
        $before=run($pdo,'SELECT * FROM api_keys WHERE id=?',[$k])->fetch();
        $job=ApiKeySyncService::claimNextJob($pdo,$worker);
        check($job!==null && $job['api_key_id']===$k && $job['sync_version']===$version,'Version '.$version.': exact claim');
        $start=iso((string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn());
        if (!$skip) { sleep(2); }
        $result=ApiKeySyncService::executeClaimedJob($pdo,$kv,$job['id'],$worker);
        $end=iso((string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn());
        $want=['job_id'=>$job['id'],'status'=>$skip?'superseded':'synchronized'];
        if (!$skip) { $want['sync_version']=$version; $want['active']=$expected['active']; }
        check($result===$want,'Version '.$version.': exact execution result');
        $row=run($pdo,'SELECT * FROM api_key_sync_queue WHERE id=?',[$job['id']])->fetch();
        check($row['status']===($skip?'superseded':'completed') && (int)$row['attempts']===1 && $row['locked_at']===null && $row['locked_by']===null && $row['last_error']===null && $row['completed_at']!==null,'Version '.$version.': queue administration');
        $after=run($pdo,'SELECT * FROM api_keys WHERE id=?',[$k])->fetch();
        check($skip?$after===$before:((int)$after['synced_version']===$version && $after['last_synced_at']!==null && $after['sync_version']===$before['sync_version']),'Version '.$version.': key administration');
        check(
            awaitValue($kv,$hash,$expected),
            'Version '.$version.': exact KV payload'
        );
        check(!$pdo->inTransaction() && ApiKeySyncService::ownsSyncLock($pdo),'Version '.$version.': transaction closed and lock retained');
    };
    //--------------------------------------------------
    // Exercise reconciliation against actual TEST KV
    //--------------------------------------------------
    $process(7,false,$expected);
    $repair = static function (string $label, ?array $actual, array $differences) use ($pdo,$kv,$k,$hash,$snapshot,$process,&$expected): void {
        $version=$expected['sync_version'];
        sleep(2);
        if ($actual===null) { $kv->delete($hash); }
        else { $kv->put($hash,$actual); }
        check(awaitValue($kv,$hash,$actual),$label.': drift fixture ready');
        run($pdo,'UPDATE api_keys SET last_synced_at=UTC_TIMESTAMP() - INTERVAL 6 MINUTE WHERE id=?',[$k]);
        $before=$snapshot();
        $inspection=ApiKeySyncService::inspectSynchronization($pdo,$kv,$k);
        check($inspection===['api_key_id'=>$k,'sync_version'=>$version,'status'=>$actual===null?'missing':'different','differences'=>$differences],$label.': exact inspection');
        check($snapshot()===$before,$label.': inspection read only');
        $result=ApiKeySyncService::scheduleReconciliation($pdo,$inspection);
        check($result===['api_key_id'=>$k,'sync_version'=>$version+1,'status'=>'scheduled'],$label.': exact scheduling');
        $after=$snapshot();
        $key=$before[0][0]; $key['sync_version']=$after[0][0]['sync_version']; $key['updated_at']=$after[0][0]['updated_at'];
        check((int)$key['sync_version']===$version+1 && $after[0][0]===$key && $after[2]===$before[2] && $after[3]===$before[3],$label.': only version and timestamp changed');
        $new=end($after[1]);
        check(count($after[1])===count($before[1])+1 && array_slice($after[1],0,-1)===$before[1] && (int)$new['sync_version']===$version+1 && $new['status']==='pending' && (int)$new['attempts']===0,$label.': exact new job and history preserved');
        check($kv->get($hash)===$actual,$label.': scheduling does not write KV');
        check(ApiKeySyncService::scheduleReconciliation($pdo,$inspection)===['api_key_id'=>$k,'sync_version'=>$version+1,'status'=>'stale'] && $snapshot()===$after,$label.': duplicate inspection rejected');
        $expected['sync_version']=$version+1;
        $process($version+1,false,$expected);
        $before=$snapshot();
        $inspection=ApiKeySyncService::inspectSynchronization($pdo,$kv,$k);
        check($inspection===['api_key_id'=>$k,'sync_version'=>$version+1,'status'=>'synchronized','differences'=>[]],$label.': repair confirmed');
        check(ApiKeySyncService::scheduleReconciliation($pdo,$inspection)===['api_key_id'=>$k,'sync_version'=>$version+1,'status'=>'unchanged'] && $snapshot()===$before,$label.': no redundant job');
    };
    $repair('Missing',null,[]);
    $repair('Version',array_replace($expected,['sync_version'=>$expected['sync_version']-1]),['sync_version']);
    $repair('Origins',array_replace($expected,['allowed_origins'=>['http://localhost:5173']]),['allowed_origins']);
    $repair('Datasets',array_replace($expected,['allowed_datasets'=>[]]),['allowed_datasets']);
    //--------------------------------------------------
    // Owner suspension without API key version change
    //--------------------------------------------------
    $actual=$expected;
    run($pdo,"UPDATE users SET status='suspended' WHERE id=?",[$u]);
    $expected=array_replace($expected,['active'=>false,'allowed_origins'=>[],'allowed_datasets'=>[],'expires_at'=>'2000-01-01T00:00:00Z']);
    $repair('Suspended owner',$actual,['active','allowed_datasets','expires_at']);
    check(ApiKeySyncService::claimNextJob($pdo,$worker)===null,'Queue exhausted');
    check((int)$pdo->query("SELECT COUNT(*) FROM api_key_sync_queue WHERE status='completed'")->fetchColumn()===6,'Six completed jobs');
} catch (Throwable $e) {
    ++$failed; echo '[ERROR] '.get_class($e).' code='.$e->getCode().' line='.$e->getLine().PHP_EOL;
} finally {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    if ($owned) {
        try {
            sleep(2); $kv->delete($hash);
            check(awaitValue($kv,$hash,null),'Temporary KV record absent after cleanup');
        } catch (Throwable $e) {
            ++$failed; echo '[ERROR] KV cleanup failed; inspect TEST hash '.$hash.PHP_EOL;
        }
    }
    if ($committed) {
        //--------------------------------------------------
        // Remove only fixtures created by this invocation
        //--------------------------------------------------
        try {
            $pdo->beginTransaction();
            if ((int)run($pdo,'SELECT COUNT(*) FROM accounts WHERE id=? AND name=?',[$a,$tag])->fetchColumn()!==1 || (int)run($pdo,'SELECT COUNT(*) FROM users WHERE id=? AND email=?',[$u,$tag.'@example.invalid'])->fetchColumn()!==1 || (int)run($pdo,'SELECT COUNT(*) FROM subscription_plans WHERE id=? AND code=?',[$plan,$tag])->fetchColumn()!==1 || (int)run($pdo,'SELECT COUNT(*) FROM api_keys WHERE id=? AND account_id=? AND name=?',[$k,$a,$tag])->fetchColumn()!==1) { throw new RuntimeException('Fixture identity mismatch.'); }
            run($pdo,'DELETE FROM api_key_sync_queue WHERE api_key_id=?',[$k]);
            run($pdo,'DELETE FROM api_keys WHERE id=? AND account_id=?',[$k,$a]);
            foreach ($datasets as $d) {
                $code=run($pdo,'SELECT code FROM datasets WHERE id=?',[$d])->fetchColumn();
                if (!is_string($code)||!str_starts_with($code,$tag.'_')) { throw new RuntimeException('Dataset identity mismatch.'); }
                run($pdo,'DELETE FROM subscription_plan_datasets WHERE subscription_plan_id=? AND dataset_id=?',[$plan,$d]);
                run($pdo,'UPDATE datasets SET current_version_id=NULL WHERE id=?',[$d]);
                run($pdo,'DELETE FROM dataset_versions WHERE dataset_id=?',[$d]);
                run($pdo,'DELETE FROM datasets WHERE id=?',[$d]);
            }
            run($pdo,'DELETE FROM account_subscriptions WHERE account_id=? AND subscription_plan_id=?',[$a,$plan]);
            run($pdo,'DELETE FROM account_members WHERE account_id=? AND user_id=?',[$a,$u]);
            run($pdo,'DELETE FROM accounts WHERE id=? AND name=?',[$a,$tag]);
            run($pdo,'DELETE FROM users WHERE id=? AND email=?',[$u,$tag.'@example.invalid']);
            run($pdo,'DELETE FROM subscription_plans WHERE id=? AND code=?',[$plan,$tag]);
            foreach (['api_keys'=>[$k,'id'],'api_key_sync_queue'=>[$k,'api_key_id'],'api_key_origins'=>[$k,'api_key_id'],'api_key_datasets'=>[$k,'api_key_id'],'accounts'=>[$a,'id'],'account_members'=>[$a,'account_id'],'account_subscriptions'=>[$a,'account_id'],'users'=>[$u,'id'],'subscription_plans'=>[$plan,'id'],'subscription_plan_datasets'=>[$plan,'subscription_plan_id']] as $table=>[$id,$column]) {
                if ((int)run($pdo,"SELECT COUNT(*) FROM $table WHERE $column=?",[$id])->fetchColumn()!==0) { throw new RuntimeException('Cleanup incomplete.'); }
            }
            foreach ($datasets as $d) { if ((int)run($pdo,'SELECT COUNT(*) FROM datasets WHERE id=?',[$d])->fetchColumn()!==0 || (int)run($pdo,'SELECT COUNT(*) FROM dataset_versions WHERE dataset_id=?',[$d])->fetchColumn()!==0) { throw new RuntimeException('Dataset cleanup incomplete.'); } }
            $pdo->commit(); check(true,'Fixture cleanup committed and verified');
        } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } ++$failed; echo '[ERROR] Cleanup failed; fixture tag: '.$tag.' code='.$e->getCode().PHP_EOL; }
    }
    if ($temporary) {
        try { $pdo->exec('DROP TEMPORARY TABLE api_key_sync_queue'); check(true,'Temporary queue removed'); }
        catch (Throwable $e) { ++$failed; echo '[ERROR] Temporary queue cleanup failed'.PHP_EOL; }
    }
    if ($locked) {
        try { ApiKeySyncService::releaseSyncLock($pdo); check(true,'Exclusive lock released'); }
        catch (Throwable $e) { ++$failed; echo '[ERROR] Lock release failed'.PHP_EOL; }
    }

}
echo "\nPassed: $passed\nFailed: $failed\nResult: ".($failed===0?'OK':'FAILED').PHP_EOL;
exit($failed===0?0:1);
