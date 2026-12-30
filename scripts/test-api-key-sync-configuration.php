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
    if ($ok) { ++$passed; } else { ++$failed; }
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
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
    check(
        $p['expires_at'] === '2000-01-01T00:00:00Z',
        $label . ': fixed expiration'
    );
    check(!$pdo->inTransaction(), $label . ': transaction closed');
}
function active(PDO $pdo, int $key, string $label): array {
    $p = ApiKeySyncService::buildEffectiveConfiguration($pdo, $key)['payload'];
    check($p['active'] === true, $label); return $p;
}

//--------------------------------------------------
// Create isolated committed fixtures
//--------------------------------------------------
$tag = 'sync_test_' . bin2hex(random_bytes(12));
$u = $a = $k = $plan = 0; $datasets = []; $committed = false;
try {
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
    run($pdo,"INSERT INTO api_key_sync_queue (api_key_id,sync_version,status) VALUES (?,7,'pending')",[$k]);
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
    //--------------------------------------------------
    // Effective configuration and read-only behavior
    //--------------------------------------------------
    $snapshot = static function () use ($pdo,$k): array {
        return array_map(fn($sql)=>run($pdo,$sql,[$k])->fetchAll(PDO::FETCH_ASSOC),[
            'SELECT * FROM api_keys WHERE id=?', 'SELECT * FROM api_key_sync_queue WHERE api_key_id=? ORDER BY id', 'SELECT * FROM api_key_origins WHERE api_key_id=? ORDER BY id', 'SELECT * FROM api_key_datasets WHERE api_key_id=? ORDER BY dataset_id']);
    };
    $before=$snapshot();
    $result=ApiKeySyncService::buildEffectiveConfiguration($pdo,$k);
    $expected=['account_id'=>$a,'api_key_id'=>$uuid,'sync_version'=>7,'active'=>true,'allowed_origins'=>[],'allowed_datasets'=>[$tag.'_a',$tag.'_z'],'expires_at'=>iso($end)];
    check($result === ['key_hash'=>$hash,'payload'=>$expected],'Exact initial configuration, types and effective dataset intersection');
    check($snapshot()===$before,'Key, queue and assignments unchanged');
    check(!$pdo->inTransaction(),'Read transaction closed');
    run($pdo,'INSERT INTO api_key_origins (api_key_id,origin) VALUES (?,?),(?,?)',[$k,'https://z.example.invalid',$k,'http://localhost:5173']);
    check(active($pdo,$k,'Active with origins')['allowed_origins']===['http://localhost:5173','https://z.example.invalid'],'Origins sorted');
    run($pdo,'UPDATE api_keys SET expires_at=? WHERE id=?',[$early,$k]);
    check(active($pdo,$k,'Future key expiry')['expires_at']===iso($early),'Earlier key expiry wins');
    run($pdo,'UPDATE api_keys SET expires_at=? WHERE id=?',[$late,$k]);
    check(active($pdo,$k,'Later key expiry')['expires_at']===iso($end),'Earlier subscription expiry wins');
    run($pdo,'UPDATE api_keys SET expires_at=? WHERE id=?',[$past,$k]); denied($pdo,$k,'Expired key');
    run($pdo,'UPDATE api_keys SET expires_at=NULL WHERE id=?',[$k]);
    foreach (['inactive','revoked'] as $status) { run($pdo,'UPDATE api_keys SET status=? WHERE id=?',[$status,$k]); denied($pdo,$k,'Key '.$status); }
    run($pdo,"UPDATE api_keys SET status='active' WHERE id=?",[$k]);
    foreach (['suspended','deleted'] as $status) { run($pdo,'UPDATE accounts SET status=? WHERE id=?',[$status,$a]); denied($pdo,$k,'Account '.$status); }
    run($pdo,"UPDATE accounts SET status='active' WHERE id=?",[$a]);
    foreach (['suspended','deleted','pending'] as $status) { run($pdo,'UPDATE users SET status=? WHERE id=?',[$status,$u]); denied($pdo,$k,'Personal owner '.$status); }
    run($pdo,"UPDATE users SET status='active',email_verified_at=NULL WHERE id=?",[$u]); denied($pdo,$k,'Unverified owner');
    run($pdo,"UPDATE accounts SET account_type='organization' WHERE id=?",[$a]); active($pdo,$k,'Organization independent of owner verification');
    run($pdo,"UPDATE users SET status='suspended' WHERE id=?",[$u]); active($pdo,$k,'Organization independent of owner suspension');
    run($pdo,"UPDATE accounts SET account_type='personal' WHERE id=?",[$a]);
    run($pdo,"UPDATE users SET status='active',email_verified_at=UTC_TIMESTAMP() WHERE id=?",[$u]);
    foreach (['free','incomplete','unpaid','paused','cancelled'] as $status) { run($pdo,'UPDATE account_subscriptions SET status=? WHERE account_id=?',[$status,$a]); denied($pdo,$k,'Subscription '.$status); }
    run($pdo,"UPDATE account_subscriptions SET status='past_due' WHERE account_id=?",[$a]);
    active($pdo,$k,'Past due subscription retains access');
    run($pdo,"UPDATE account_subscriptions SET status='trialing' WHERE account_id=?",[$a]); active($pdo,$k,'Trialing subscription');
    run($pdo,"UPDATE account_subscriptions SET status='active',cancel_at_period_end=1 WHERE account_id=?",[$a]); active($pdo,$k,'Cancellation at period end retains access');
    run($pdo,'UPDATE account_subscriptions SET current_period_start=?,current_period_end=? WHERE account_id=?',[$past,$past,$a]); denied($pdo,$k,'Expired subscription');
    run($pdo,'UPDATE account_subscriptions SET current_period_start=?,current_period_end=? WHERE account_id=?',[$early,$end,$a]); denied($pdo,$k,'Future subscription');
    run($pdo,'UPDATE account_subscriptions SET current_period_start=?,current_period_end=? WHERE account_id=?',[$past,$end,$a]);
    run($pdo,'UPDATE subscription_plans SET active=0 WHERE id=?',[$plan]); denied($pdo,$k,'Inactive plan');
    run($pdo,'UPDATE subscription_plans SET active=1,api_access_enabled=0 WHERE id=?',[$plan]); denied($pdo,$k,'Plan without API access');
    run($pdo,'UPDATE subscription_plans SET api_access_enabled=1 WHERE id=?',[$plan]);
    run($pdo,'DELETE FROM subscription_plan_datasets WHERE subscription_plan_id=? AND dataset_id=?',[$plan,$datasets[0]]);
    check(active($pdo,$k,'Entitlement removed')['allowed_datasets']===[$tag.'_a'],'Removed entitlement excluded');
    run($pdo,"UPDATE datasets SET status='inactive' WHERE id=?",[$datasets[1]]);
    check(active($pdo,$k,'Dataset deactivated')['allowed_datasets']===[],'No effective datasets');
    run($pdo,'DELETE FROM api_key_origins WHERE api_key_id=?',[$k]);
    check(active($pdo,$k,'No assigned origins')['allowed_origins']===[],'Empty origins preserved');
    run($pdo,'INSERT INTO api_key_origins (api_key_id,origin) VALUES (?,?)',[$k,'https://EXAMPLE.invalid']);
    expect(fn()=>ApiKeySyncService::buildEffectiveConfiguration($pdo,$k),RuntimeException::class,'Noncanonical origin rejected');
    check(!$pdo->inTransaction(),'Rollback after invalid origin');
    run($pdo,'DELETE FROM api_key_origins WHERE api_key_id=?',[$k]);
    expect(fn()=>ApiKeySyncService::buildEffectiveConfiguration($pdo,0),InvalidArgumentException::class,'Invalid ID');
    $missing=(int)$pdo->query('SELECT COALESCE(MAX(id),0)+1 FROM api_keys')->fetchColumn();
    expect(fn()=>ApiKeySyncService::buildEffectiveConfiguration($pdo,$missing),DomainException::class,'Unknown key');
    check(!$pdo->inTransaction(),'Rollback after unknown key');
    $pdo->beginTransaction();
    expect(fn()=>ApiKeySyncService::buildEffectiveConfiguration($pdo,$k),LogicException::class,'Existing transaction rejected');
    check($pdo->inTransaction(),'Caller transaction preserved'); $pdo->rollBack();
    active($pdo,$k,'Connection usable after errors');
} catch (Throwable $e) {
    ++$failed; echo '[ERROR] '.get_class($e).' code='.$e->getCode().' line='.$e->getLine().PHP_EOL;
} finally {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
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
}
echo "\nPassed: $passed\nFailed: $failed\nResult: ".($failed===0?'OK':'FAILED').PHP_EOL;
exit($failed===0?0:1);
