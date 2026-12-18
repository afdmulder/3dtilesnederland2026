<?php

declare(strict_types=1);

//--------------------------------------------------
// Require CLI execution and LOCAL environment
//--------------------------------------------------

if (PHP_SAPI !== 'cli') {
    exit(1);
}

if (getenv('MIGRATION_ENV') !== 'local') {
    throw new RuntimeException('Explicit LOCAL environment required.');
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/Uuid.php';
require_once __DIR__ . '/../lib/AccountAuthorization.php';
require_once __DIR__ . '/../lib/SubscriptionService.php';
require_once __DIR__ . '/../lib/ApiKeyService.php';
require_once __DIR__ . '/../lib/ApiKeyAccessService.php';

$pdo = database_pdo();

if (
    getenv('APP_ENV') !== 'local'
    || $pdo->query('SELECT DATABASE()')->fetchColumn()
        !== 'u310942610_3dtiles_local'
) {
    throw new RuntimeException('LOCAL database required.');
}

//--------------------------------------------------
// Initialize test counters
//--------------------------------------------------

$passed = 0;
$failed = 0;

$userIds = [];
$accountIds = [];
$keyIds = [];

//--------------------------------------------------
// Test helpers
//--------------------------------------------------

function check(bool $condition, string $label): void
{
    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

function expectDenied(
    callable $callback,
    string $label
): void {
    try {
        $callback();
        check(false, $label);
    } catch (DomainException $e) {
        check(true, $label);
    }
}

function execute(
    PDO $pdo,
    string $sql,
    array $parameters = []
): void {
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
}

//--------------------------------------------------
// Create temporary user
//--------------------------------------------------

function createUser(PDO $pdo): int
{
    global $userIds;

    $uuid = Uuid::v4();

    execute(
        $pdo,
        "INSERT INTO users (
            uuid,
            email,
            status,
            email_verified_at,
            session_version
        )
        VALUES (
            ?, ?, 'active', UTC_TIMESTAMP(), 1
        )",
        [
            $uuid,
            $uuid . '@example.invalid',
        ]
    );

    $id = (int) $pdo->lastInsertId();

    $userIds[] = $id;

    return $id;
}

//--------------------------------------------------
// Create temporary account and subscription
//--------------------------------------------------

function createAccount(
    PDO $pdo,
    string $type,
    int $ownerId,
    int $planId,
    string $status
): int {
    global $accountIds;

    execute(
        $pdo,
        "INSERT INTO accounts (
            uuid,
            name,
            account_type,
            status
        )
        VALUES (?, ?, ?, 'active')",
        [
            Uuid::v4(),
            'Integrated authorization test',
            $type,
        ]
    );

    $accountId = (int) $pdo->lastInsertId();

    $accountIds[] = $accountId;

    execute(
        $pdo,
        "INSERT INTO account_members (
            account_id,
            user_id,
            role
        )
        VALUES (?, ?, 'owner')",
        [$accountId, $ownerId]
    );

    execute(
        $pdo,
        "INSERT INTO account_subscriptions (
            account_id,
            subscription_plan_id,
            status,
            current_period_start,
            current_period_end
        )
        VALUES (
            ?, ?, ?,
            UTC_TIMESTAMP() - INTERVAL 1 DAY,
            UTC_TIMESTAMP() + INTERVAL 30 DAY
        )",
        [$accountId, $planId, $status]
    );

    return $accountId;
}


//--------------------------------------------------
// Query and exception helpers
//--------------------------------------------------

function scalar(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchColumn();
}

function expectException(callable $callback, string $type, string $label): void
{
    try {
        $callback();
        check(false, $label);
    } catch (Throwable $e) {
        if (!$e instanceof $type) {
            throw $e;
        }
        check(true, $label);
    }
}

//--------------------------------------------------
// Resolve existing plans without modifying seed data
//--------------------------------------------------

$plans = $pdo->query("SELECT code, id FROM subscription_plans
    WHERE code IN ('FREE', 'DATA')")->fetchAll(PDO::FETCH_KEY_PAIR);
if (!isset($plans['FREE'], $plans['DATA'])) {
    throw new RuntimeException('Required plans missing.');
}

$datasetIds = [];
$versionIds = [];

//--------------------------------------------------
// Create isolated dataset and publication fixtures
//--------------------------------------------------
function fixture(PDO $pdo, int $plan, string $status, ?string $versionStatus, bool $entitled = true): array
{
    global $datasetIds, $versionIds;
    $uuid = Uuid::v4();
    $code = 'test_' . str_replace('-', '', $uuid);
    execute($pdo, 'INSERT INTO datasets (uuid,code,name,status) VALUES (?,?,?,?)',
        [$uuid,$code,json_encode(['nl'=>'Test','en'=>'Test']),$status]);
    $id = (int)$pdo->lastInsertId();
    $datasetIds[] = $id;
    if ($versionStatus !== null) {
        execute($pdo, 'INSERT INTO dataset_versions (uuid,dataset_id,version,storage_prefix,status,published_at) VALUES (?,?,?,?,?,?)',
            [Uuid::v4(),$id,'1',$code.'/current',$versionStatus,$versionStatus === 'published' ? gmdate('Y-m-d H:i:s') : null]);
        $vid = (int)$pdo->lastInsertId();
        $versionIds[] = $vid;
        execute($pdo,'UPDATE datasets SET current_version_id=? WHERE id=?',[$vid,$id]);
    }
    if ($entitled) {
        execute($pdo,'INSERT INTO subscription_plan_datasets (subscription_plan_id,dataset_id) VALUES (?,?)',[$plan,$id]);
    }
    return ['id'=>$id,'code'=>$code];
}
function state(PDO $pdo, int $id, string $uuid): array
{
    return [
        (int)scalar($pdo,'SELECT sync_version FROM api_keys WHERE id=?',[$id]),
        (int)scalar($pdo,'SELECT COUNT(*) FROM api_key_sync_queue WHERE api_key_id=?',[$id]),
        (int)scalar($pdo,"SELECT COUNT(*) FROM audit_log WHERE entity_type='api_key' AND entity_uuid=?",[$uuid]),
    ];
}
function mutation(PDO $pdo,int $id,string $uuid,int $account,int $owner,array $before,string $event,string $code): void
{
    $after=state($pdo,$id,$uuid);
    check($after === array_map(fn($v)=>$v+1,$before),'Version, queue and audit increment exactly once');
    check((int)scalar($pdo,"SELECT COUNT(*) FROM api_key_sync_queue WHERE api_key_id=? AND sync_version=? AND status='pending'",[$id,$after[0]])===1,'Correct pending queue entry');
    $meta=json_decode((string)scalar($pdo,"SELECT metadata FROM audit_log WHERE entity_type='api_key' AND entity_uuid=? AND user_id=? AND event_type=? ORDER BY id DESC LIMIT 1",[$uuid,$owner,$event]),true);
    check(is_array($meta)&&($meta['dataset_code']??null)===$code&&($meta['account_id']??null)===$account&&($meta['sync_version']??null)===$after[0],'Correct dataset audit metadata');
}

try {
    foreach (['addDataset','removeDataset'] as $method) {
        expectException(fn()=>ApiKeyAccessService::$method($pdo,1,1,'1',Uuid::v4(),'test'),LogicException::class,"$method requires transaction");
    }
    $pdo->beginTransaction();
    $owner=createUser($pdo); $editor=createUser($pdo); $viewer=createUser($pdo); $outsider=createUser($pdo);
    $plan=(int)$plans['DATA'];
    $account=createAccount($pdo,'organization',$owner,$plan,'active');
    $foreign=createAccount($pdo,'personal',$outsider,$plan,'active');
    foreach ([$editor=>'editor',$viewer=>'viewer'] as $user=>$role) {
        execute($pdo,'INSERT INTO account_members (account_id,user_id,role) VALUES (?,?,?)',[$account,$user,$role]);
    }
    $key=ApiKeyService::create($pdo,$owner,$account,'1','Dataset test');
    $uuid=$key['uuid'];
    $id=(int)scalar($pdo,'SELECT id FROM api_keys WHERE uuid=?',[$uuid]); $keyIds[]=$id;
    $other=ApiKeyService::create($pdo,$outsider,$foreign,'1','Foreign test');
    $keyIds[]=(int)scalar($pdo,'SELECT id FROM api_keys WHERE uuid=?',[$other['uuid']]);
    $get=fn()=>ApiKeyAccessService::getDatasets($pdo,$owner,$account,'1',$uuid);
    $add=fn($code)=>ApiKeyAccessService::addDataset($pdo,$owner,$account,'1',$uuid,$code);
    $remove=fn($code)=>ApiKeyAccessService::removeDataset($pdo,$owner,$account,'1',$uuid,$code);
    $a=fixture($pdo,$plan,'active','published'); $b=fixture($pdo,$plan,'active','published');
    $code=$a['code']; $second=$b['code'];
    check($get()===[],'New key has no datasets');
    $before=state($pdo,$id,$uuid);
    check($add(strtoupper($code))===[$code],'Add normalized dynamic dataset');
    mutation($pdo,$id,$uuid,$account,$owner,$before,'api_key.dataset_added',$code);
    $before=state($pdo,$id,$uuid);
    check($add($code)===[$code],'Duplicate is no-op');
    check(state($pdo,$id,$uuid)===$before,'Duplicate leaves state unchanged');
    $expected=[$code,$second]; sort($expected,SORT_STRING);
    check($add($second)===$expected,'Multiple datasets sorted');
    $before=state($pdo,$id,$uuid);
    foreach ([['draft','published',true],['inactive','published',true],['archived','published',true],['active',null,true],['active','draft',true],['active','deprecated',true],['active','archived',true],['active','published',false]] as [$status,$vs,$entitled]) {
        $d=fixture($pdo,$plan,$status,$vs,$entitled);
        expectDenied(fn()=>$add($d['code']),"Denied $status / ".($vs??'no version').' / entitled '.(int)$entitled);
    }
    expectDenied(fn()=>$add('unknown_'.bin2hex(random_bytes(12))),'Unknown dataset denied');
    foreach (['','*','../test','test/path','test code',str_repeat('a',101)] as $invalid) {
        foreach ([$add,$remove] as $i=>$call) expectException(fn()=>$call($invalid),InvalidArgumentException::class,'Invalid code rejected: '.($i?'remove':'add'));
    }
    check($get()===$expected && state($pdo,$id,$uuid)===$before,'Rejected requests leave assignments and state unchanged');
    foreach ([$editor,$viewer] as $user) {
        check(ApiKeyAccessService::getDatasets($pdo,$user,$account,'1',$uuid)===$expected,'Member can read');
        foreach (['addDataset','removeDataset'] as $method) expectDenied(fn()=>ApiKeyAccessService::$method($pdo,$user,$account,'1',$uuid,$code),'Non-owner mutation denied');
    }
    expectDenied(fn()=>ApiKeyAccessService::getDatasets($pdo,$outsider,$account,'1',$uuid),'Outsider read denied');
    expectDenied(fn()=>ApiKeyAccessService::getDatasets($pdo,$owner,$account,'0',$uuid),'Stale session denied');
    foreach (['getDatasets','addDataset','removeDataset'] as $method) {
        $args=[$pdo,$owner,$account,'1',$other['uuid']]; if($method!=='getDatasets')$args[]=$code;
        expectDenied(fn()=>ApiKeyAccessService::$method(...$args),'Foreign key denied '.$method);
    }
    foreach (['addDataset','removeDataset'] as $method) expectDenied(fn()=>ApiKeyAccessService::$method($pdo,$outsider,$account,'1',$uuid,$code),'Outsider mutation denied');
    check(state($pdo,$id,$uuid)===$before,'Authorization failures leave state unchanged');
    execute($pdo,"UPDATE datasets SET status='inactive' WHERE id=?",[$a['id']]);
    check($get()===$expected,'Inactive dataset remains assigned');
    check($add($code)===$expected,'Existing unavailable assignment is no-op');
    check($remove($code)===[$second],'Inactive dataset removable');
    mutation($pdo,$id,$uuid,$account,$owner,$before,'api_key.dataset_removed',$code);
    $before=state($pdo,$id,$uuid);
    check($remove($code)===[$second]&&state($pdo,$id,$uuid)===$before,'Missing removal no-op');
    execute($pdo,"UPDATE datasets SET status='active' WHERE id=?",[$a['id']]);
    execute($pdo,'DELETE FROM subscription_plan_datasets WHERE subscription_plan_id=? AND dataset_id=?',[$plan,$b['id']]);
    check($get()===[$second],'Lost entitlement remains visible');
    check($remove($second)===[],'Lost entitlement removable');
    $add($code);
    execute($pdo,'UPDATE account_subscriptions SET current_period_start=UTC_TIMESTAMP()-INTERVAL 30 DAY,current_period_end=UTC_TIMESTAMP()-INTERVAL 1 DAY WHERE account_id=?',[$account]);
    $c=fixture($pdo,$plan,'active','published')['code'];
    expectDenied(fn()=>$add($c),'Expired subscription denies expansion');
    check($add($code)===[$code],'Expired subscription duplicate no-op');
    check($get()===[$code]&&$remove($code)===[],'Expired subscription read and remove');
    execute($pdo,"UPDATE account_subscriptions SET current_period_start=UTC_TIMESTAMP()-INTERVAL 1 DAY,current_period_end=UTC_TIMESTAMP()+INTERVAL 30 DAY WHERE account_id=?",[$account]);
    $add($code);
    execute($pdo,"UPDATE account_subscriptions SET subscription_plan_id=?,status='free' WHERE account_id=?",[(int)$plans['FREE'],$account]);
    expectDenied(fn()=>$add($c),'FREE denies expansion');
    check($remove($code)===[],'FREE permits removal');
    execute($pdo,"UPDATE account_subscriptions SET subscription_plan_id=?,status='active' WHERE account_id=?",[$plan,$account]);
    ApiKeyService::deactivate($pdo,$owner,$account,'1',$uuid);
    check($add($code)===[$code]&&$remove($code)===[],'Inactive key editable');
    ApiKeyService::reactivate($pdo,$owner,$account,'1',$uuid);
    $add($code);
    execute($pdo,'UPDATE api_keys SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 DAY WHERE id=?',[$id]);
    expectDenied(fn()=>$add($c),'Expired key denies expansion');
    check($add($code)===[$code]&&$remove($code)===[],'Expired key duplicate and removal allowed');
    execute($pdo,'UPDATE api_keys SET expires_at=NULL WHERE id=?',[$id]);
    $before=state($pdo,$id,$uuid);
    ApiKeyAccessService::addOrigin($pdo,$owner,$account,'1',$uuid,'http://localhost:5173');
    $add($code);
    check(state($pdo,$id,$uuid)===array_map(fn($v)=>$v+2,$before),'Origins and datasets share synchronization sequence');
    check($remove($code)===[] && scalar($pdo,'SELECT status FROM api_keys WHERE id=?',[$id])==='active','Last removal preserves active key');
    $add($code); ApiKeyService::revoke($pdo,$owner,$account,'1',$uuid);
    $before=state($pdo,$id,$uuid);
    foreach ([$code,$c] as $d) {expectDenied(fn()=>$add($d),'Revoked add denied');expectDenied(fn()=>$remove($d),'Revoked remove denied');}
    check($get()===[$code]&&state($pdo,$id,$uuid)===$before,'Revoked assignments readable and unchanged');
    check($before[0]===$before[1],'One queue entry per version');
    check((int)scalar($pdo,'SELECT synced_version FROM api_keys WHERE id=?',[$id])===0,'No external synchronization');
} catch(Throwable $e) {
    $failed++; echo '[ERROR] '.get_class($e).': '.$e->getMessage()."\n";
} finally {
    if($pdo->inTransaction())$pdo->rollBack();
}

//--------------------------------------------------
// Verify fixture rollback
//--------------------------------------------------
$remainingRecords=0;
foreach ([['users','id',$userIds],['accounts','id',$accountIds],['account_members','account_id',$accountIds],['account_subscriptions','account_id',$accountIds],['audit_log','user_id',$userIds],['api_keys','account_id',$accountIds],['api_key_sync_queue','api_key_id',$keyIds],['api_key_origins','api_key_id',$keyIds],['api_key_datasets','api_key_id',$keyIds],['api_key_datasets','dataset_id',$datasetIds],['subscription_plan_datasets','dataset_id',$datasetIds],['dataset_versions','dataset_id',$datasetIds],['dataset_versions','id',$versionIds],['datasets','id',$datasetIds]] as [$table,$column,$ids]) {
    $remaining=0; foreach($ids as $fixtureId)$remaining+=(int)scalar($pdo,"SELECT COUNT(*) FROM $table WHERE $column=?",[$fixtureId]);
    $remainingRecords+=$remaining; check($remaining===0,"Rollback removed temporary $table ($column)");
}
echo "\nPassed: $passed\nFailed: $failed\nTotal: ".($passed+$failed)."\nRemaining records: $remainingRecords\n";
exit($failed===0&&$remainingRecords===0?0:1);
