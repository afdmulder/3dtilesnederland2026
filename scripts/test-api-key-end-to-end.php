<?php
declare(strict_types=1);

//--------------------------------------------------
// Require CLI and explicit LOCAL environment
//--------------------------------------------------
if (PHP_SAPI !== 'cli' || getenv('MIGRATION_ENV') !== 'local') { exit(1); }
ini_set('zend.exception_ignore_args', '1');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/Uuid.php';
require_once __DIR__ . '/../lib/ApiKeyService.php';
require_once __DIR__ . '/../lib/ApiKeyAccessService.php';
require_once __DIR__ . '/../lib/ApiKeySyncService.php';
$pdo = database_pdo();
if (getenv('APP_ENV') !== 'local' || $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'u310942610_3dtiles_local') { throw new RuntimeException('LOCAL database required.'); }
$passed = $failed = 0;
function check(bool $ok, string $label): void {
    global $passed;
    if (!$ok) { echo '[FAIL] '.$label.PHP_EOL; throw new RuntimeException('Assertion failed.'); }
    ++$passed; echo '[PASS] '.$label.PHP_EOL;
}
function run(PDO $pdo, string $sql, array $args = []): PDOStatement {
    $s = $pdo->prepare($sql); $s->execute($args); return $s;
}
$tag = 'e2e_test_'.bin2hex(random_bytes(12));
$locked = $temporary = $committed = false;
$u = $a = $plan = $d = $v = $k = 0;
$kv = new CloudflareKvService();
$kvOwned = $r2Owned = false;
$hash = '';
$object = 's3://3dtilesnederland-test/'.$tag.'/current/tileset.json';
function aws(array $args): void {
    $command = array_merge(['aws'], $args, ['--profile','3dtilesnederland-test','--no-cli-pager']);
    $process = proc_open($command, [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']], $pipes);
    if (!is_resource($process) || proc_close($process) !== 0) { throw new RuntimeException('AWS CLI operation failed.'); }
}
function awaitCheck(callable $fn, string $label): void {
    $deadline = hrtime(true) + 180_000_000_000;
    do {
        if ($fn()) { check(true,$label); return; }
        if (hrtime(true) >= $deadline) { check(false,$label); }
        sleep(5);
    } while (true);
}
function httpCheck(string $key,string $dataset,string $origin,int $status,?string $body = null): bool {
    $ch = curl_init('https://api-local.3dtiles.nl/v1/'.$key.'/'.$dataset.'/tileset.json');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>20,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Origin: '.$origin]]);
    try {
        $result = curl_exec($ch);
        return is_string($result) && curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===$status && ($body===null || $result===$body);
    } finally { curl_close($ch); }
}
try {
    //--------------------------------------------------
    // Isolate synchronization queue
    //--------------------------------------------------
    check(ApiKeySyncService::acquireSyncLock($pdo), 'Exclusive lock acquired');
    $locked = true;
    $pdo->exec('CREATE TEMPORARY TABLE e2e_queue_template LIKE api_key_sync_queue');
    try {
        $pdo->exec('CREATE TEMPORARY TABLE api_key_sync_queue LIKE e2e_queue_template');
        $temporary = true;
    } finally { $pdo->exec('DROP TEMPORARY TABLE e2e_queue_template'); }
    check((int)$pdo->query('SELECT COUNT(*) FROM api_key_sync_queue')->fetchColumn() === 0, 'Isolated queue empty');
    //--------------------------------------------------
    // Create isolated fixtures through existing services
    //--------------------------------------------------
    echo 'Fixture tag: '.$tag.PHP_EOL;
    $pdo->beginTransaction();
    run($pdo, 'INSERT INTO subscription_plans (code,name,api_access_enabled,max_api_keys,max_origins_per_key) VALUES (?,?,1,5,10)', [$tag,'{"en":"E2E test"}']);
    $plan = (int)$pdo->lastInsertId();
    run($pdo, "INSERT INTO users (uuid,email,status,email_verified_at,session_version) VALUES (?,?,'active',UTC_TIMESTAMP(),1)", [Uuid::v4(),$tag.'@example.invalid']);
    $u = (int)$pdo->lastInsertId();
    run($pdo, "INSERT INTO accounts (uuid,name,account_type,status) VALUES (?,?,'personal','active')", [Uuid::v4(),$tag]);
    $a = (int)$pdo->lastInsertId();
    run($pdo, "INSERT INTO account_members (account_id,user_id,role) VALUES (?,?,'owner')", [$a,$u]);
    run($pdo, "INSERT INTO account_subscriptions (account_id,subscription_plan_id,status,current_period_start,current_period_end) VALUES (?,?,'active',UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()+INTERVAL 30 DAY)", [$a,$plan]);
    run($pdo, "INSERT INTO datasets (uuid,code,name,status) VALUES (?,?,?,'active')", [Uuid::v4(),$tag,'{"nl":"Test","en":"Test"}']);
    $d = (int)$pdo->lastInsertId();
    run($pdo, "INSERT INTO dataset_versions (uuid,dataset_id,version,storage_prefix,status,published_at) VALUES (?,?,?,?,'published',UTC_TIMESTAMP())", [Uuid::v4(),$d,'1',$tag.'/current']);
    $v = (int)$pdo->lastInsertId();
    run($pdo,'UPDATE datasets SET current_version_id=? WHERE id=?',[$v,$d]);
    run($pdo,'INSERT INTO subscription_plan_datasets (subscription_plan_id,dataset_id) VALUES (?,?)',[$plan,$d]);
    $key = ApiKeyService::create($pdo,$u,$a,'1',$tag);
    $uuid = $key['uuid'];
    $k = (int)run($pdo,'SELECT id FROM api_keys WHERE uuid=? AND account_id=?',[$uuid,$a])->fetchColumn();
    check($k > 0 && ApiKeyGenerator::isValid($key['key']), 'Service created valid API key');
    check(run($pdo,'SELECT key_hash FROM api_keys WHERE id=?',[$k])->fetchColumn() === hash('sha256',$key['key']), 'Stored hash matches');
    check(ApiKeyAccessService::addOrigin($pdo,$u,$a,'1',$uuid,'https://sandcastle.cesium.com') === ['https://sandcastle.cesium.com'], 'Origin assigned');
    check(ApiKeyAccessService::addDataset($pdo,$u,$a,'1',$uuid,$tag) === [$tag], 'Dataset assigned');
    $pdo->commit(); $committed = true;
    check((int)run($pdo,"SELECT COUNT(*) FROM api_key_sync_queue WHERE api_key_id=? AND status='pending'",[$k])->fetchColumn() === 3,'Three pending versions');
    $payload = ApiKeySyncService::buildEffectiveConfiguration($pdo,$k)['payload'];
    check($payload['active'] === true && $payload['sync_version'] === 3 && $payload['allowed_origins'] === ['https://sandcastle.cesium.com'] && $payload['allowed_datasets'] === [$tag], 'Effective configuration correct');
    //--------------------------------------------------
    // Publish one isolated R2 object and process queue
    //--------------------------------------------------
    $hash = hash('sha256',$key['key']);
    check($kv->get($hash) === null,'Temporary KV record absent');
    $kvOwned = true;
    $file = tempnam(sys_get_temp_dir(),'e2e_');
    if ($file === false) { throw new RuntimeException('Temporary file failed.'); }
    $body = json_encode(['asset'=>['version'=>'1.1'],'geometricError'=>0,'root'=>['boundingVolume'=>['sphere'=>[0,0,0,1]],'geometricError'=>0]],JSON_THROW_ON_ERROR);
    try {
        if (file_put_contents($file,$body) !== strlen($body)) { throw new RuntimeException('Temporary file write failed.'); }
        $r2Owned = true;
        aws(['s3','cp',$file,$object,'--content-type','application/json','--only-show-errors']);
        check(true,'Temporary R2 object uploaded');
    } finally { unlink($file); }
    $worker = 'integration-'.$tag;
    foreach ([1,2,3] as $version) {
        $job = ApiKeySyncService::claimNextJob($pdo,$worker);
        check($job!==null && $job['api_key_id']===$k && $job['sync_version']===$version,'Exact claim version '.$version);
        $result = ApiKeySyncService::executeClaimedJob($pdo,$kv,$job['id'],$worker);
        check($result['status']===($version===3?'synchronized':'superseded'),'Correct execution version '.$version);
    }
    check(ApiKeySyncService::claimNextJob($pdo,$worker)===null,'Queue exhausted');
    check((int)run($pdo,'SELECT synced_version FROM api_keys WHERE id=?',[$k])->fetchColumn()===3,'Database synchronized version 3');
    awaitCheck(fn()=> $kv->get($hash)===$payload,'Exact KV payload');
    awaitCheck(fn()=>httpCheck($key['key'],$tag,'https://sandcastle.cesium.com',200,$body),'Live HTTP 200 and exact R2 content');
    check(httpCheck($key['key'],$tag,'https://example.com',403),'Unauthorized origin denied');
    check(httpCheck($key['key'],'buildings_nl','https://sandcastle.cesium.com',403),'Unauthorized dataset denied');
    //--------------------------------------------------
    // Verify live access changes through existing services
    //--------------------------------------------------
    $origin = 'https://sandcastle.cesium.com';
    $version = 3;
    $transition = function (callable $mutation, array $origins, array $datasets, bool $active, int $httpStatus, string $label) use ($pdo,$kv,$k,$worker,$hash,$key,$tag,$origin,$body,&$version): void {
        $pdo->beginTransaction();
        $mutation();
        $pdo->commit();
        ++$version;
        $payload = ApiKeySyncService::buildEffectiveConfiguration($pdo,$k)['payload'];
        check($payload['sync_version']===$version && $payload['active']===$active && $payload['allowed_origins']===$origins && $payload['allowed_datasets']===$datasets,$label.' effective configuration');
        $job = ApiKeySyncService::claimNextJob($pdo,$worker);
        check($job!==null && $job['api_key_id']===$k && $job['sync_version']===$version,$label.' exact queue claim');
        $result = ApiKeySyncService::executeClaimedJob($pdo,$kv,$job['id'],$worker);
        check($result['status']==='synchronized',$label.' synchronized');
        check((int)run($pdo,'SELECT synced_version FROM api_keys WHERE id=?',[$k])->fetchColumn()===$version && ApiKeySyncService::claimNextJob($pdo,$worker)===null,$label.' database and queue consistent');
        awaitCheck(fn()=> $kv->get($hash)===$payload,$label.' exact KV payload');
        awaitCheck(fn()=>httpCheck($key['key'],$tag,$origin,$httpStatus,$httpStatus===200?$body:null),$label.' live HTTP '.$httpStatus);
    };
    $transition(fn()=>ApiKeyAccessService::removeOrigin($pdo,$u,$a,'1',$uuid,$origin),[],[$tag],true,403,'Remove origin');
    $transition(fn()=>ApiKeyAccessService::addOrigin($pdo,$u,$a,'1',$uuid,$origin),[$origin],[$tag],true,200,'Restore origin');
    $transition(fn()=>ApiKeyAccessService::removeDataset($pdo,$u,$a,'1',$uuid,$tag),[$origin],[],true,403,'Remove dataset');
    $transition(fn()=>ApiKeyAccessService::addDataset($pdo,$u,$a,'1',$uuid,$tag),[$origin],[$tag],true,200,'Restore dataset');
    //--------------------------------------------------
    // Verify API key lifecycle and terminal revocation
    //--------------------------------------------------
    $transition(fn()=>ApiKeyService::deactivate($pdo,$u,$a,'1',$uuid),[],[],false,401,'Deactivate key');
    $transition(fn()=>ApiKeyService::reactivate($pdo,$u,$a,'1',$uuid),[$origin],[$tag],true,200,'Reactivate key');
    $transition(fn()=>ApiKeyService::revoke($pdo,$u,$a,'1',$uuid),[],[],false,401,'Revoke key');
    $pdo->beginTransaction();
    $denied = false;
    try {
        ApiKeyService::reactivate($pdo,$u,$a,'1',$uuid);
    } catch (DomainException $e) {
        $denied = true;
    } finally {
        $pdo->rollBack();
    }
    check($denied,'Revoked key cannot be reactivated');
    check((int)run($pdo,"SELECT COUNT(*) FROM api_keys WHERE id=? AND status='revoked' AND revoked_at IS NOT NULL AND sync_version=10 AND synced_version=10",[$k])->fetchColumn()===1 && ApiKeySyncService::claimNextJob($pdo,$worker)===null,'Revoked key remains synchronized and terminal');
    unset($key);
} catch (Throwable $e) {
    ++$failed; echo '[ERROR] '.get_class($e).' code='.$e->getCode().' line='.$e->getLine().PHP_EOL;
} finally {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    //--------------------------------------------------
    // Remove external fixtures before database cleanup
    //--------------------------------------------------
    if ($kvOwned) {
        try { $kv->delete($hash); awaitCheck(fn()=> $kv->get($hash)===null,'Temporary KV record removed'); }
        catch (Throwable $e) { ++$failed; echo '[ERROR] KV cleanup failed; TEST hash '.$hash.PHP_EOL; }
    }
    if ($r2Owned) {
        try { aws(['s3','rm',$object,'--only-show-errors']); check(true,'Temporary R2 object removed'); }
        catch (Throwable $e) { ++$failed; echo '[ERROR] R2 cleanup failed; fixture tag '.$tag.PHP_EOL; }
    }
    //--------------------------------------------------
    // Remove only committed fixtures owned by this run
    //--------------------------------------------------
    if ($committed) {
        try {
            $pdo->beginTransaction();
            foreach ([['users','email',$u,$tag.'@example.invalid'],['accounts','name',$a,$tag],['subscription_plans','code',$plan,$tag],['datasets','code',$d,$tag],['api_keys','name',$k,$tag]] as [$table,$column,$id,$value]) {
                if ((int)run($pdo,"SELECT COUNT(*) FROM $table WHERE id=? AND $column=?",[$id,$value])->fetchColumn() !== 1) { throw new RuntimeException('Fixture identity mismatch.'); }
            }
            run($pdo,'DELETE FROM audit_log WHERE user_id=? AND entity_uuid=?',[$u,$uuid]);
            run($pdo,'DELETE FROM api_key_sync_queue WHERE api_key_id=?',[$k]);
            run($pdo,'DELETE FROM api_keys WHERE id=? AND account_id=?',[$k,$a]);
            run($pdo,'DELETE FROM subscription_plan_datasets WHERE subscription_plan_id=? AND dataset_id=?',[$plan,$d]);
            run($pdo,'UPDATE datasets SET current_version_id=NULL WHERE id=?',[$d]);
            run($pdo,'DELETE FROM dataset_versions WHERE id=? AND dataset_id=?',[$v,$d]);
            run($pdo,'DELETE FROM datasets WHERE id=?',[$d]);
            run($pdo,'DELETE FROM account_subscriptions WHERE account_id=? AND subscription_plan_id=?',[$a,$plan]);
            run($pdo,'DELETE FROM account_members WHERE account_id=? AND user_id=?',[$a,$u]);
            run($pdo,'DELETE FROM accounts WHERE id=?',[$a]);
            run($pdo,'DELETE FROM users WHERE id=?',[$u]);
            run($pdo,'DELETE FROM subscription_plans WHERE id=?',[$plan]);
            foreach ([['users','id',$u],['accounts','id',$a],['subscription_plans','id',$plan],['datasets','id',$d],['dataset_versions','dataset_id',$d],['api_keys','id',$k],['api_key_sync_queue','api_key_id',$k],['api_key_origins','api_key_id',$k],['api_key_datasets','api_key_id',$k],['audit_log','user_id',$u],['account_members','account_id',$a],['account_subscriptions','account_id',$a],['subscription_plan_datasets','dataset_id',$d]] as [$table,$column,$id]) {
                if ((int)run($pdo,"SELECT COUNT(*) FROM $table WHERE $column=?",[$id])->fetchColumn() !== 0) { throw new RuntimeException('Cleanup incomplete.'); }
            }
            $pdo->commit(); check(true,'Fixture cleanup committed and verified');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            ++$failed; echo '[ERROR] Cleanup failed; fixture tag: '.$tag.' line='.$e->getLine().PHP_EOL;
        }
    }
    if ($temporary) {
        try { $pdo->exec('DROP TEMPORARY TABLE api_key_sync_queue'); check(true,'Temporary queue removed'); }
        catch (Throwable $e) { ++$failed; echo '[ERROR] Queue cleanup failed'.PHP_EOL; }
    }
    if ($locked) {
        try { ApiKeySyncService::releaseSyncLock($pdo); check(true,'Exclusive lock released'); }
        catch (Throwable $e) { ++$failed; echo '[ERROR] Lock release failed'.PHP_EOL; }
    }
}
echo "\nPassed: $passed\nFailed: $failed\nResult: ".($failed===0?'OK':'FAILED').PHP_EOL;
exit($failed===0?0:1);
