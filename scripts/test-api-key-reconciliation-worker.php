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
function iso(string $date): string { return str_replace(' ', 'T', $date) . 'Z'; }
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
$cursorFile = getenv("HOME") . "/private/3dtilesnederland/reconciliation/local/cursor";
$owned = false;
$locked = false;
$hash = '';

//--------------------------------------------------
// Create isolated committed fixtures
//--------------------------------------------------
$tag = 'sync_test_' . bin2hex(random_bytes(12));
$u = $a = $k = $plan = 0; $datasets = []; $committed = false;
try {
    check(ApiKeySyncService::acquireSyncLock($pdo),'Exclusive lock acquired');
    $locked=true;
    check((int)$pdo->query('SELECT COUNT(*) FROM api_key_sync_queue')->fetchColumn()===0,'Permanent queue empty');
    check((int)$pdo->query('SELECT COUNT(*) FROM api_keys')->fetchColumn()===0,'Permanent API keys empty');
    check(is_file($cursorFile) && file_get_contents($cursorFile)==="0\n", "Cursor initially zero");
    $pdo->beginTransaction();
    run($pdo, "INSERT INTO subscription_plans (code,name,api_access_enabled,max_api_keys,max_origins_per_key) VALUES (?, ?,1,5,10)", [$tag,'{"en":"Sync test"}']);
    $plan = (int)$pdo->lastInsertId();
    run($pdo,"INSERT INTO users (uuid,email,status,email_verified_at,session_version) VALUES (?,?,'active',UTC_TIMESTAMP(),1)",[Uuid::v4(),$tag.'@example.invalid']);
    $u = (int)$pdo->lastInsertId();
    run($pdo,"INSERT INTO accounts (uuid,name,account_type,status) VALUES (?,?,'personal','active')",[Uuid::v4(),$tag]);
    $a = (int)$pdo->lastInsertId();
    run($pdo,"INSERT INTO account_members (account_id,user_id,role) VALUES (?,?,'owner')",[$a,$u]);
    $now = new DateTimeImmutable((string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn(),new DateTimeZone('UTC'));
    $past=$now->modify('-2 days')->format('Y-m-d H:i:s'); $end=$now->modify('+30 days')->format('Y-m-d H:i:s');
    run($pdo,"INSERT INTO account_subscriptions (account_id,subscription_plan_id,status,current_period_start,current_period_end) VALUES (?,?,'active',?,?)",[$a,$plan,$past,$end]);
    $uuid=Uuid::v4(); $hash=hash('sha256',random_bytes(32));
    run($pdo,"INSERT INTO api_keys (uuid,account_id,created_by_user_id,name,key_hash,key_prefix,status,sync_version,synced_version,last_synced_at) VALUES (?,?,?,?,?,?,'active',7,7,UTC_TIMESTAMP()-INTERVAL 6 MINUTE)",[$uuid,$a,$u,$tag,$hash,substr($hash,0,8)]);
    $k=(int)$pdo->lastInsertId();
    run($pdo,"INSERT INTO api_key_sync_queue (api_key_id,sync_version,status,next_attempt_at,attempts,completed_at) VALUES (?,7,'completed',UTC_TIMESTAMP(),1,UTC_TIMESTAMP())",[$k]);
    run($pdo,'INSERT INTO api_key_origins (api_key_id,origin) VALUES (?,?)',[$k,'http://localhost:5173']);
    $pdo->commit(); $committed=true;
    echo 'Fixture tag: '.$tag.PHP_EOL;
    if ($kv->get($hash) !== null) { throw new RuntimeException('Temporary KV key already exists.'); }
    check(true,'Temporary KV key absent');
    $owned=true;
    //--------------------------------------------------
    // Execute the actual CLI worker in a separate process
    //--------------------------------------------------
    $expected=['account_id'=>$a,'api_key_id'=>$uuid,'sync_version'=>8,'active'=>true,'allowed_origins'=>['http://localhost:5173'],'allowed_datasets'=>[],'expires_at'=>iso($end)];
    $worker = static function (string $script): array {
        $lines=[]; $exit=1;
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/'.$script).' 2>&1',$lines,$exit);
        return [$exit,implode("\n",$lines)];
    };
    $old=run($pdo,'SELECT * FROM api_key_sync_queue WHERE api_key_id=?',[$k])->fetch();
    ApiKeySyncService::releaseSyncLock($pdo); $locked=false;
    [$exit,$output]=$worker('reconcile-api-keys.php');
    check($exit===0,'Reconciliation exit code zero');
    check(str_contains($output,'reason=scan_complete processed=1 unchanged=0 scheduled=1'),'Exactly one repair scheduled');
    check(ApiKeySyncService::acquireSyncLock($pdo),'Reconciliation released lock'); $locked=true;
    check(file_get_contents($cursorFile)==="0\n",'Cursor reset after complete scan');
    $rows=run($pdo,'SELECT * FROM api_key_sync_queue WHERE api_key_id=? ORDER BY sync_version',[$k])->fetchAll();
    check(count($rows)===2 && $rows[0]===$old && (int)$rows[1]['sync_version']===8 && $rows[1]['status']==='pending' && (int)$rows[1]['attempts']===0,'Repair queued and history preserved');
    $key=run($pdo,'SELECT * FROM api_keys WHERE id=?',[$k])->fetch();
    check((int)$key['sync_version']===8 && (int)$key['synced_version']===7,'Repair version administration');
    check($kv->get($hash)===null,'Reconciliation did not write KV');
    ApiKeySyncService::releaseSyncLock($pdo); $locked=false;
    [$exit,$output]=$worker('sync-api-keys.php');
    check($exit===0 && str_contains($output,'reason=queue_empty recovered=0 processed=1 synchronized=1 superseded=0 unsuccessful=0'),'Repair worker synchronized one job');
    check(ApiKeySyncService::acquireSyncLock($pdo),'Repair worker released lock'); $locked=true;
    $rows=run($pdo,'SELECT * FROM api_key_sync_queue WHERE api_key_id=? ORDER BY sync_version',[$k])->fetchAll();
    $key=run($pdo,'SELECT * FROM api_keys WHERE id=?',[$k])->fetch();
    check(count($rows)===2 && $rows[0]===$old && $rows[1]['status']==='completed' && (int)$rows[1]['attempts']===1 && (int)$key['synced_version']===8,'Repair completed');
    check(awaitValue($kv,$hash,$expected),'Exact repaired KV payload');
    ApiKeySyncService::releaseSyncLock($pdo); $locked=false;
    [$exit,$output]=$worker('reconcile-api-keys.php');
    check($exit===0 && str_contains($output,'reason=scan_complete processed=1 unchanged=1 scheduled=0'),'Second scan unchanged');
    check(ApiKeySyncService::acquireSyncLock($pdo),'Second scan released lock'); $locked=true;
    check(run($pdo,'SELECT * FROM api_key_sync_queue WHERE api_key_id=? ORDER BY sync_version',[$k])->fetchAll()===$rows && run($pdo,'SELECT * FROM api_keys WHERE id=?',[$k])->fetch()===$key,'Second scan left records unchanged');
    check(file_get_contents($cursorFile)==="0\n",'Final cursor zero');
} catch (Throwable $e) {
    ++$failed; echo '[ERROR] '.get_class($e).' code='.$e->getCode().' line='.$e->getLine().PHP_EOL;
} finally {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    if ($committed && !$locked) {
        try { $locked=ApiKeySyncService::acquireSyncLock($pdo); } catch (Throwable $e) { $locked=false; }
        if (!$locked) { ++$failed; echo "[ERROR] Cleanup requires exclusive lock; fixture tag: $tag\n"; }
    }
    if ($owned && $locked) {
        try {
            sleep(2); $kv->delete($hash);
            check(awaitValue($kv,$hash,null),'Temporary KV record absent after cleanup');
        } catch (Throwable $e) {
            ++$failed; echo '[ERROR] KV cleanup failed; fixture tag: '.$tag.PHP_EOL;
        }
    }
    if ($committed && $locked) {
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
    if ($locked) {
        try { ApiKeySyncService::releaseSyncLock($pdo); check(true,'Exclusive lock released'); }
        catch (Throwable $e) { ++$failed; echo '[ERROR] Lock release failed'.PHP_EOL; }
    }

}
echo "\nPassed: $passed\nFailed: $failed\nResult: ".($failed===0?'OK':'FAILED').PHP_EOL;
exit($failed===0?0:1);
