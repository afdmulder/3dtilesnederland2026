<?php

declare(strict_types=1);

//--------------------------------------------------
// Require CLI execution and LOCAL environment
//--------------------------------------------------

if (PHP_SAPI !== 'cli') {
    exit(1);
}

putenv('MIGRATION_ENV=local');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/Uuid.php';
require_once __DIR__ . '/../lib/AccountAuthorization.php';
require_once __DIR__ . '/../lib/SubscriptionService.php';
require_once __DIR__ . '/../lib/ApiKeyService.php';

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

$unexpected = false;
echo "3DTilesNederland - API Key Creation, Read, Update and Status Tests (LOCAL)\n\n";

try {
    expectException(
        fn() => ApiKeyService::create($pdo, 1, 1, '1', 'Test'),
        LogicException::class, 'Transaction required'
    );
    expectException(
        fn() => ApiKeyService::update($pdo,1,1,'1',Uuid::v4(),'Test',null,null),
        LogicException::class, 'Update requires transaction'
    );
    foreach (['deactivate','reactivate','revoke'] as $method) {
        expectException(fn()=>ApiKeyService::$method($pdo,1,1,'1',Uuid::v4()),LogicException::class,"$method requires transaction");
    }
    $pdo->beginTransaction();

    //--------------------------------------------------
    // Create isolated fixtures
    //--------------------------------------------------

    $owner = createUser($pdo);
    $freeOwner = createUser($pdo);
    $orgOwner = createUser($pdo);
    $editor = createUser($pdo);
    $viewer = createUser($pdo);
    $outsider = createUser($pdo);
    $account = createAccount($pdo, 'personal', $owner, (int)$plans['DATA'], 'active');
    $free = createAccount($pdo, 'personal', $freeOwner, (int)$plans['FREE'], 'free');
    $org = createAccount($pdo, 'organization', $orgOwner, (int)$plans['DATA'], 'active');
    foreach ([$editor => 'editor', $viewer => 'viewer'] as $id => $role) {
        execute($pdo, 'INSERT INTO account_members (account_id,user_id,role) VALUES (?,?,?)', [$org,$id,$role]);
    }
    $create = fn(string $name = 'Test key', ?string $description = null, ?string $expiry = null) =>
        ApiKeyService::create($pdo,$owner,$account,'1',$name,$description,$expiry);

    //--------------------------------------------------
    // Reject unauthorized and invalid requests
    //--------------------------------------------------

    foreach ([
        [$freeOwner,$free,'1','FREE owner denied'],
        [$editor,$org,'1','Editor denied'],
        [$viewer,$org,'1','Viewer denied'],
        [$outsider,$org,'1','Outsider denied'],
        [$owner,$org,'1','Cross-account owner denied'],
        [$owner,$account,'0','Stale session denied'],
    ] as [$uid,$aid,$version,$label]) {
        expectDenied(fn() => ApiKeyService::create($pdo,$uid,$aid,$version,'Denied'),$label);
    }
    foreach (['', '   ', str_repeat('a',151), "a\x00b", "\xFF"] as $i => $name) {
        expectException(fn() => $create($name), InvalidArgumentException::class, 'Invalid name '.($i+1));
    }
    foreach ([str_repeat('a',501), "a\x00b", "\xFF"] as $i => $description) {
        expectException(fn() => $create('Test',$description), InvalidArgumentException::class, 'Invalid description '.($i+1));
    }
    foreach (['', '2030-02-30 12:00:00', '2030-01-01T12:00:00Z', '2000-01-01 00:00:00'] as $i => $expiry) {
        expectException(fn() => $create('Test',null,$expiry), InvalidArgumentException::class, 'Invalid expiration '.($i+1));
    }
    foreach ([$account,$free,$org] as $aid) {
        check((int)scalar($pdo,'SELECT COUNT(*) FROM api_keys WHERE account_id=?',[$aid])===0,'Rejected requests created no keys');
    }

    //--------------------------------------------------
    // Verify creation, storage and transactional outbox
    //--------------------------------------------------

    $expiry = gmdate('Y-m-d H:i:s',time()+86400*7);
    $result = $create('  Test key  ','  Test description  ',$expiry);
    $stmt = $pdo->prepare('SELECT * FROM api_keys WHERE uuid=? AND account_id=?');
    $stmt->execute([$result['uuid'],$account]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) { throw new RuntimeException('Created key missing.'); }
    $keyId = (int)$row['id'];
    $keyIds[] = $keyId;
    check(ApiKeyGenerator::isValid($result['key']),'Valid original key returned');
    check(!array_key_exists('key_hash',$result),'Hash absent from response');
    check($row['key_hash']===hash('sha256',$result['key']),'Stored SHA-256 hash matches');
    check($row['key_prefix']===substr($result['key'],0,8) && $result['key_prefix']===$row['key_prefix'],'Correct prefix');
    check(!str_contains(json_encode($row,JSON_THROW_ON_ERROR),$result['key']),'Original key absent from stored row');
    check((int)$row['created_by_user_id']===$owner,'Correct creator');
    check($row['name']==='Test key' && $result['name']===$row['name'],'Normalized name');
    check($row['description']==='Test description' && $result['description']===$row['description'],'Normalized description');
    check($row['expires_at']===$expiry && $result['expires_at']===$expiry,'Correct expiration');
    check($row['status']==='active' && $result['status']==='active','Initial active status');
    check((int)$row['sync_version']===1 && (int)$row['synced_version']===0 && $row['last_synced_at']===null,'Initial sync state');
    check((int)scalar($pdo,"SELECT COUNT(*) FROM api_key_sync_queue WHERE api_key_id=? AND sync_version=1 AND status='pending' AND attempts=0",[$keyId])===1,'Initial pending queue entry');
    check((int)scalar($pdo,'SELECT COUNT(*) FROM api_key_origins WHERE api_key_id=?',[$keyId])===0,'No initial origins');
    check((int)scalar($pdo,'SELECT COUNT(*) FROM api_key_datasets WHERE api_key_id=?',[$keyId])===0,'No initial datasets');
    $audit = $pdo->prepare("SELECT * FROM audit_log WHERE entity_uuid=? AND entity_type='api_key' AND event_type='api_key.created'");
    $audit->execute([$result['uuid']]);
    $events = $audit->fetchAll(PDO::FETCH_ASSOC);
    check(count($events)===1 && (int)($events[0]['user_id']??0)===$owner,'Correct creation audit event');
    $auditJson = json_encode($events,JSON_THROW_ON_ERROR);
    check(!str_contains($auditJson,$result['key']) && !str_contains($auditJson,$row['key_hash']),'No key or hash in audit event');
    unset($result,$row,$events,$auditJson);

    //--------------------------------------------------
    // Enforce quota, including inactive and expired keys
    //--------------------------------------------------

    $limit = SubscriptionService::requireApiAccess($pdo,$account,true)['max_api_keys'];
    if ($limit < 2 || $limit > 100) { throw new RuntimeException('Unexpected DATA quota for fixture.'); }
    for ($i=1; $i<$limit; $i++) {
        $new = $create('Quota test '.$i);
        $keyIds[] = (int)scalar($pdo,'SELECT id FROM api_keys WHERE uuid=? AND account_id=?',[$new['uuid'],$account]);
        unset($new);
    }
    check((int)scalar($pdo,'SELECT COUNT(*) FROM api_keys WHERE account_id=?',[$account])===$limit,'Account filled to plan quota');
    expectDenied(fn()=>$create(),'Quota denies additional key');
    execute($pdo,"UPDATE api_keys SET status='inactive' WHERE id=? AND account_id=?",[$keyId,$account]);
    expectDenied(fn()=>$create(),'Inactive key counts towards quota');
    execute($pdo,"UPDATE api_keys SET status='active', expires_at=UTC_TIMESTAMP()-INTERVAL 1 DAY WHERE id=? AND account_id=?",[$keyId,$account]);
    expectDenied(fn()=>$create(),'Expired key counts towards quota');
    execute($pdo,"UPDATE api_keys SET status='revoked', revoked_at=UTC_TIMESTAMP() WHERE id=? AND account_id=?",[$keyId,$account]);
    $new = $create('Replacement','   ');
    $keyIds[] = (int)scalar($pdo,'SELECT id FROM api_keys WHERE uuid=? AND account_id=?',[$new['uuid'],$account]);
    check($new['description']===null && $new['expires_at']===null,'Optional metadata normalized');
    unset($new);
    check((int)scalar($pdo,"SELECT COUNT(*) FROM api_keys WHERE account_id=? AND status IN ('active','inactive')",[$account])===$limit,'Revoked key frees quota slot');
    expectDenied(fn()=>$create(),'Replacement fills quota again');
    $new = ApiKeyService::create($pdo,$orgOwner,$org,'1','Organization key');
    $keyIds[] = (int)scalar($pdo,'SELECT id FROM api_keys WHERE uuid=? AND account_id=?',[$new['uuid'],$org]);
    unset($new);
    check((int)scalar($pdo,'SELECT COUNT(*) FROM api_keys WHERE account_id=?',[$org])===1,'Independent organization quota');
    foreach ($keyIds as $id) {
        check((int)scalar($pdo,'SELECT COUNT(*) FROM api_key_sync_queue WHERE api_key_id=?',[$id])===1,'One queue entry per created key');
    }

    //--------------------------------------------------
    // Verify read methods and account isolation
    //--------------------------------------------------

    $auditBefore = 0;
    foreach ($userIds as $uid) {
        $auditBefore += (int)scalar($pdo, 'SELECT COUNT(*) FROM audit_log WHERE user_id=?', [$uid]);
    }
    $list = fn(int $uid, int $aid, string $version = '1') =>
        ApiKeyService::getAll($pdo, $uid, $aid, $version);
    $get = fn(int $uid, int $aid, string $uuid, string $version = '1') =>
        ApiKeyService::getByUuid($pdo, $uid, $aid, $version, $uuid);

    $expected = $pdo->prepare('SELECT uuid FROM api_keys WHERE account_id=? ORDER BY created_at DESC, id DESC');
    $expected->execute([$account]);
    $expectedUuids = $expected->fetchAll(PDO::FETCH_COLUMN);
    $personalKeys = $list($owner, $account);
    check(count($personalKeys) === $limit + 1, 'Owner sees all keys including revoked');
    check(array_column($personalKeys, 'uuid') === $expectedUuids, 'Newest keys first');
    $orgKeys = $list($orgOwner, $org);
    check(count($orgKeys) === 1, 'Organization owner sees own key');
    $orgUuid = $orgKeys[0]['uuid'];
    $personalUuid = $expectedUuids[0];
    check($list($freeOwner, $free) === [], 'FREE account without keys returns empty array');
    foreach ([$editor => 'Editor', $viewer => 'Viewer'] as $uid => $role) {
        check($list($uid, $org) === $orgKeys, "$role can list keys");
        check($get($uid, $org, $orgUuid) === $orgKeys[0], "$role can read key");
    }
    foreach ([[$outsider,$org,'1','Outsider'], [$owner,$org,'1','Cross-account owner'], [$owner,$account,'0','Stale session']] as [$uid,$aid,$version,$label]) {
        expectDenied(fn() => $list($uid,$aid,$version), "$label denied list");
        expectDenied(fn() => $get($uid,$aid,$aid === $org ? $orgUuid : $personalUuid,$version), "$label denied detail");
    }
    expectDenied(fn() => $get($owner,$account,$orgUuid), 'Foreign key UUID denied in own account');
    expectDenied(fn() => $get($owner,$account,Uuid::v4()), 'Unknown UUID denied');
    expectException(fn() => $get($owner,$account,'invalid'), InvalidArgumentException::class, 'Invalid UUID denied');
    check($get($owner,$account,strtoupper($personalUuid)) === $personalKeys[0], 'Normalized UUID returns correct metadata');
    $fields = ['uuid','name','description','key_prefix','status','expires_at','revoked_at','created_at','updated_at','sync_version','synced_version','last_synced_at'];
    foreach (array_merge($personalKeys,$orgKeys) as $metadata) {
        check(array_keys($metadata) === $fields, 'List exposes only safe metadata');
        $detail = in_array($metadata['uuid'],$expectedUuids,true)
            ? $get($owner,$account,$metadata['uuid'])
            : $get($orgOwner,$org,$metadata['uuid']);
        check($detail === $metadata, 'Detail matches safe list metadata');
    }
    $revokedUuid = scalar($pdo,'SELECT uuid FROM api_keys WHERE id=? AND account_id=?',[$keyId,$account]);
    check($get($owner,$account,$revokedUuid)['status'] === 'revoked', 'Revoked key remains visible');
    execute($pdo,"UPDATE api_keys SET status='inactive' WHERE uuid=? AND account_id=?",[$personalUuid,$account]);
    check($get($owner,$account,$personalUuid)['status'] === 'inactive', 'Inactive key remains visible');
    execute($pdo,'UPDATE account_subscriptions SET current_period_end=UTC_TIMESTAMP() WHERE account_id=?',[$account]);
    check(count($list($owner,$account)) === $limit+1, 'Expired subscription retains list access');
    check($get($owner,$account,$personalUuid)['uuid'] === $personalUuid, 'Expired subscription retains detail access');
    execute($pdo,"UPDATE accounts SET status='suspended' WHERE id=?",[$account]);
    expectDenied(fn() => $list($owner,$account), 'Suspended account denied list');
    expectDenied(fn() => $get($owner,$account,$personalUuid), 'Suspended account denied detail');
    execute($pdo,"UPDATE accounts SET status='active' WHERE id=?",[$account]);
    execute($pdo,"UPDATE users SET status='suspended' WHERE id=?",[$owner]);
    expectDenied(fn() => $list($owner,$account), 'Suspended user denied list');
    expectDenied(fn() => $get($owner,$account,$personalUuid), 'Suspended user denied detail');
    $auditAfter = 0;
    foreach ($userIds as $uid) {
        $auditAfter += (int)scalar($pdo,'SELECT COUNT(*) FROM audit_log WHERE user_id=?',[$uid]);
    }
    check($auditAfter === $auditBefore, 'Read actions create no audit entries');
    foreach ($keyIds as $id) {
        check((int)scalar($pdo,"SELECT COUNT(*) FROM api_key_sync_queue WHERE api_key_id=? AND sync_version=1 AND status='pending'",[$id])===1
            && (int)scalar($pdo,'SELECT COUNT(*) FROM api_key_sync_queue WHERE api_key_id=?',[$id])===1
            && (int)scalar($pdo,'SELECT sync_version FROM api_keys WHERE id=?',[$id])===1,
            'Read actions leave synchronization state unchanged');
    }

    //--------------------------------------------------
    // Verify metadata updates and transactional outbox
    //--------------------------------------------------

    execute($pdo,"UPDATE users SET status='active' WHERE id=?",[$owner]);
    execute($pdo,'UPDATE account_subscriptions SET current_period_end=UTC_TIMESTAMP()+INTERVAL 30 DAY WHERE account_id=?',[$account]);
    $update = fn(int $uid, int $aid, string $uuid, string $name, ?string $description, ?string $expiry, string $version = '1') =>
        ApiKeyService::update($pdo,$uid,$aid,$version,$uuid,$name,$description,$expiry);
    $targetId = (int)scalar($pdo,'SELECT id FROM api_keys WHERE account_id=? AND uuid=?',[$account,$personalUuid]);
    $original = $get($owner,$account,$personalUuid);
    $originalHash = scalar($pdo,'SELECT key_hash FROM api_keys WHERE id=?',[$targetId]);
    $auditCount = fn() => (int)scalar($pdo,"SELECT COUNT(*) FROM audit_log WHERE entity_uuid=? AND event_type='api_key.updated'",[$personalUuid]);
    $queueCount = fn() => (int)scalar($pdo,'SELECT COUNT(*) FROM api_key_sync_queue WHERE api_key_id=?',[$targetId]);
    $future = gmdate('Y-m-d H:i:s',time()+86400*14);

    foreach ([[$editor,$org,$orgUuid,'1','Editor'],[$viewer,$org,$orgUuid,'1','Viewer'],[$outsider,$org,$orgUuid,'1','Outsider'],[$owner,$org,$orgUuid,'1','Cross-account owner'],[$owner,$account,$orgUuid,'1','Foreign UUID'],[$owner,$account,$personalUuid,'0','Stale session'],[$owner,$account,$revokedUuid,'1','Revoked key'],[$owner,$account,Uuid::v4(),'1','Unknown UUID']] as [$uid,$aid,$uuid,$version,$label]) {
        expectDenied(fn() => $update($uid,$aid,$uuid,'Denied',null,null,$version), "$label denied update");
    }
    foreach (['',str_repeat('a',151),"a\x00b","\xFF"] as $i => $name) {
        expectException(fn() => $update($owner,$account,$personalUuid,$name,null,null),InvalidArgumentException::class,'Invalid update name '.($i+1));
    }
    foreach ([str_repeat('a',501),"a\x00b","\xFF"] as $i => $description) {
        expectException(fn() => $update($owner,$account,$personalUuid,'Valid',$description,null),InvalidArgumentException::class,'Invalid update description '.($i+1));
    }
    foreach (['','2030-02-30 12:00:00','2030-01-01T12:00:00Z','2000-01-01 00:00:00'] as $i => $date) {
        expectException(fn() => $update($owner,$account,$personalUuid,'Valid',null,$date),InvalidArgumentException::class,'Invalid update expiration '.($i+1));
    }
    check($get($owner,$account,$personalUuid)===$original && $auditCount()===0 && $queueCount()===1,'Rejected updates leave target unchanged');

    $changed = $update($owner,$account,$personalUuid,'  Renamed key  ',null,null);
    check($changed['name']==='Renamed key' && $changed['status']==='inactive','Owner renames inactive key');
    check($changed['sync_version']===1 && $queueCount()===1,'Name update does not enqueue synchronization');
    check($auditCount()===1,'Name update creates audit event');
    $changed = $update($owner,$account,$personalUuid,'Renamed key','  New description  ',null);
    check($changed['description']==='New description','Description normalized');
    check($changed['sync_version']===1 && $queueCount()===1 && $auditCount()===2,'Description update audited without synchronization');
    check($update($owner,$account,$personalUuid,'Renamed key','New description',null)===$changed && $auditCount()===2 && $queueCount()===1,'No-op update leaves metadata audit and queue unchanged');
    $changed = $update($owner,$account,$personalUuid,'Renamed key','New description',$future);
    check($changed['expires_at']===$future && $changed['sync_version']===2,'Expiration update increments sync version');
    check($queueCount()===2 && (int)scalar($pdo,"SELECT COUNT(*) FROM api_key_sync_queue WHERE api_key_id=? AND sync_version=2 AND status='pending' AND attempts=0",[$targetId])===1,'Expiration update creates pending version 2');
    $changed = $update($owner,$account,$personalUuid,'Renamed key','New description',null);
    check($changed['expires_at']===null && $changed['sync_version']===3 && $queueCount()===3,'Removing expiration enqueues version 3');
    check((int)scalar($pdo,"SELECT COUNT(*) FROM api_key_sync_queue WHERE api_key_id=? AND sync_version=3 AND status='pending'",[$targetId])===1,'Version 3 pending');
    check($changed['synced_version']===0 && $changed['last_synced_at']===null,'Update does not claim successful synchronization');
    check(array_keys($changed)===$fields,'Update exposes only safe metadata');
    check($auditCount()===4,'Four actual updates audited');
    $auditStmt = $pdo->prepare("SELECT metadata FROM audit_log WHERE entity_uuid=? AND event_type='api_key.updated' ORDER BY id");
    $auditStmt->execute([$personalUuid]);
    $auditRows = $auditStmt->fetchAll(PDO::FETCH_COLUMN);
    $expectedChanges = [['name'],['description'],['expires_at'],['expires_at']];
    foreach ($auditRows as $i => $json) {
        $metadata = json_decode($json,true,512,JSON_THROW_ON_ERROR);
        check($metadata['changed_fields']===($expectedChanges[$i]??null) && $metadata['account_id']===$account && $metadata['sync_version']===[1,1,2,3][$i] && !str_contains($json,$originalHash),'Correct safe update audit metadata');
    }

    //--------------------------------------------------
    // Verify updates after subscription and key expiration
    //--------------------------------------------------

    execute($pdo,'UPDATE account_subscriptions SET current_period_end=UTC_TIMESTAMP() WHERE account_id=?',[$account]);
    $changed = $update($owner,$account,$personalUuid,'Expired subscription name','New description',null);
    check($changed['name']==='Expired subscription name' && $changed['sync_version']===3,'Expired subscription allows name update');
    expectDenied(fn() => $update($owner,$account,$personalUuid,'Denied',null,$future),'Expired subscription denies expiration update');
    check($get($owner,$account,$personalUuid)===$changed && $queueCount()===3 && $auditCount()===5,'Denied expiration update leaves metadata and outbox unchanged');
    $past = '2000-01-01 00:00:00';
    execute($pdo,'UPDATE api_keys SET expires_at=? WHERE id=? AND account_id=?',[$past,$targetId,$account]);
    $changed = $update($owner,$account,$personalUuid,'Expired key name','New description',$past);
    check($changed['name']==='Expired key name' && $changed['expires_at']===$past && $changed['sync_version']===3,'Unchanged past expiration permits metadata update');
    expectDenied(fn() => $update($owner,$account,$personalUuid,'Denied',null,null),'Expired subscription denies removal of past expiration');
    check($get($owner,$account,$personalUuid)===$changed && $queueCount()===3 && $auditCount()===6,'Denied removal leaves state unchanged');
    check(scalar($pdo,'SELECT key_hash FROM api_keys WHERE id=?',[$targetId])===$originalHash && $changed['key_prefix']===$original['key_prefix'],'Original hash and prefix unchanged');
    execute($pdo,"UPDATE accounts SET status='suspended' WHERE id=?",[$account]);
    expectDenied(fn() => $update($owner,$account,$personalUuid,'Denied',null,$past),'Suspended account denied update');
    execute($pdo,"UPDATE accounts SET status='active' WHERE id=?",[$account]);
    execute($pdo,"UPDATE users SET status='suspended' WHERE id=?",[$owner]);
    expectDenied(fn() => $update($owner,$account,$personalUuid,'Denied',null,$past),'Suspended user denied update');
    execute($pdo,"UPDATE users SET status='active' WHERE id=?",[$owner]);
    check($get($owner,$account,$personalUuid)===$changed && $auditCount()===6 && $queueCount()===3,'Suspension denials leave state unchanged');

    //--------------------------------------------------
    // Verify status transitions and transactional outbox
    //--------------------------------------------------

    $status = fn(string $method,int $uid,int $aid,string $uuid,string $version='1') =>
        ApiKeyService::$method($pdo,$uid,$aid,$version,$uuid);
    $snapshot = function(int $uid,int $aid,string $uuid) use ($pdo,$get): array {
        return [
            $get($uid,$aid,$uuid),
            (int)scalar($pdo,'SELECT COUNT(*) FROM audit_log WHERE entity_uuid=?',[$uuid]),
            (int)scalar($pdo,'SELECT COUNT(*) FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.uuid=?',[$uuid]),
        ];
    };
    $before = $snapshot($owner,$account,$personalUuid);
    $orgBefore = $snapshot($orgOwner,$org,$orgUuid);
    foreach (['deactivate','reactivate','revoke'] as $method) {
        foreach ([[$editor,$org,$orgUuid,'1','editor'],[$viewer,$org,$orgUuid,'1','viewer'],[$outsider,$org,$orgUuid,'1','outsider'],[$owner,$org,$orgUuid,'1','foreign account'],[$owner,$account,$orgUuid,'1','foreign UUID'],[$owner,$account,$personalUuid,'0','stale session'],[$owner,$account,Uuid::v4(),'1','unknown UUID']] as [$uid,$aid,$uuid,$version,$label]) {
            expectDenied(fn()=>$status($method,$uid,$aid,$uuid,$version),"$method denies $label");
        }
        expectException(fn()=>$status($method,$owner,$account,'invalid'),InvalidArgumentException::class,"$method denies invalid UUID");
    }
    check($snapshot($owner,$account,$personalUuid)===$before && $snapshot($orgOwner,$org,$orgUuid)===$orgBefore,'Denied status requests leave both keys unchanged');
    expectDenied(fn()=>$status('reactivate',$owner,$account,$personalUuid),'Expired subscription denies reactivation');
    check($snapshot($owner,$account,$personalUuid)===$before,'Denied reactivation leaves state unchanged');
    execute($pdo,'UPDATE account_subscriptions SET current_period_end=UTC_TIMESTAMP()+INTERVAL 30 DAY WHERE account_id=?',[$account]);
    expectDenied(fn()=>$status('reactivate',$owner,$account,$personalUuid),'Expired key denies reactivation with valid subscription');
    check($snapshot($owner,$account,$personalUuid)===$before,'Expired key denial leaves state unchanged');
    $update($owner,$account,$personalUuid,$changed['name'],$changed['description'],null);
    $transition = function(string $method,int $uid,int $aid,string $uuid,string $expected) use ($pdo,$status,$snapshot,$fields): array {
        $before = $snapshot($uid,$aid,$uuid);
        $result = $status($method,$uid,$aid,$uuid);
        $after = $snapshot($uid,$aid,$uuid);
        $version = $before[0]['sync_version']+1;
        check($result===$after[0] && $result['status']===$expected && $result['sync_version']===$version && array_keys($result)===$fields,"$method returns correct safe metadata");
        check($after[1]===$before[1]+1 && $after[2]===$before[2]+1,"$method adds one audit and queue record");
        check($result['synced_version']===$before[0]['synced_version'] && $result['last_synced_at']===$before[0]['last_synced_at'],"$method does not claim synchronization");
        check(($result['revoked_at']!==null)===($expected==='revoked'),"$method sets correct revoked timestamp");
        check((int)scalar($pdo,"SELECT COUNT(*) FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.uuid=? AND q.sync_version=? AND q.status='pending' AND q.attempts=0",[$uuid,$version])===1,"$method enqueues correct version");
        $event = ['active'=>'api_key.reactivated','inactive'=>'api_key.deactivated','revoked'=>'api_key.revoked'][$expected];
        $stmt = $pdo->prepare('SELECT event_type,user_id,entity_type,metadata FROM audit_log WHERE entity_uuid=? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$uuid]);
        $audit = $stmt->fetch(PDO::FETCH_ASSOC);
        $metadata = json_decode($audit['metadata'],true,512,JSON_THROW_ON_ERROR);
        check($audit['event_type']===$event && (int)$audit['user_id']===$uid && $audit['entity_type']==='api_key' && $metadata===['account_id'=>$aid,'previous_status'=>$before[0]['status'],'new_status'=>$expected,'sync_version'=>$version],"$method records correct audit metadata");
        return $result;
    };
    $noop = function(string $method,int $uid,int $aid,string $uuid) use ($status,$snapshot): void {
        $before = $snapshot($uid,$aid,$uuid);
        check($status($method,$uid,$aid,$uuid)===$before[0] && $snapshot($uid,$aid,$uuid)===$before,"Repeated $method is a no-op");
    };
    $transition('reactivate',$owner,$account,$personalUuid,'active');
    $noop('reactivate',$owner,$account,$personalUuid);
    execute($pdo,'UPDATE account_subscriptions SET current_period_end=UTC_TIMESTAMP() WHERE account_id=?',[$account]);
    $noop('reactivate',$owner,$account,$personalUuid);
    $transition('deactivate',$owner,$account,$personalUuid,'inactive');
    $noop('deactivate',$owner,$account,$personalUuid);
    expectDenied(fn()=>$status('reactivate',$owner,$account,$personalUuid),'Inactive key cannot reactivate with expired subscription');
    $transition('revoke',$owner,$account,$personalUuid,'revoked');
    $noop('revoke',$owner,$account,$personalUuid);
    $before = $snapshot($owner,$account,$personalUuid);
    expectDenied(fn()=>$status('reactivate',$owner,$account,$personalUuid),'Revoked key cannot reactivate');
    expectDenied(fn()=>$status('deactivate',$owner,$account,$personalUuid),'Revoked key cannot deactivate');
    check($snapshot($owner,$account,$personalUuid)===$before,'Revoked key remains unchanged');
    check(scalar($pdo,'SELECT key_hash FROM api_keys WHERE id=?',[$targetId])===$originalHash && $before[0]['key_prefix']===$original['key_prefix'],'Status transitions preserve hash and prefix');
    check((int)scalar($pdo,"SELECT COUNT(*) FROM api_keys WHERE account_id=? AND status IN ('active','inactive')",[$account])===$limit-1,'Revocation releases one quota slot');
    $orgBefore = $snapshot($orgOwner,$org,$orgUuid);
    execute($pdo,"UPDATE accounts SET status='suspended' WHERE id=?",[$org]);
    expectDenied(fn()=>$status('revoke',$orgOwner,$org,$orgUuid),'Suspended account denies revoke');
    execute($pdo,"UPDATE accounts SET status='active' WHERE id=?",[$org]);
    execute($pdo,"UPDATE users SET status='suspended' WHERE id=?",[$orgOwner]);
    expectDenied(fn()=>$status('deactivate',$orgOwner,$org,$orgUuid),'Suspended owner denies deactivate');
    execute($pdo,"UPDATE users SET status='active' WHERE id=?",[$orgOwner]);
    check($snapshot($orgOwner,$org,$orgUuid)===$orgBefore,'Suspension denials preserve organization key');
    $transition('revoke',$orgOwner,$org,$orgUuid,'revoked');
    $noop('revoke',$orgOwner,$org,$orgUuid);

} catch (Throwable $e) {
    $unexpected = true;
    $failed++;
    echo '[FAIL] Unexpected exception: '.get_class($e)."\n";
} finally {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    echo "\nTemporary test transaction rolled back.\n";
}

//--------------------------------------------------
// Verify rollback of temporary records
//--------------------------------------------------

$remainingRecords = 0;

foreach ([
    ['users', 'id', $userIds],
    ['accounts', 'id', $accountIds],
    ['account_members', 'account_id', $accountIds],
    ['account_subscriptions', 'account_id', $accountIds],
    ['audit_log', 'user_id', $userIds],
    ['api_keys', 'account_id', $accountIds],
    ['api_key_sync_queue', 'api_key_id', $keyIds],
    ['api_key_origins', 'api_key_id', $keyIds],
    ['api_key_datasets', 'api_key_id', $keyIds],
] as [$table, $column, $ids]) {

    $remaining = 0;

    $statement = $pdo->prepare(
        "SELECT COUNT(*)
         FROM {$table}
         WHERE {$column} = ?"
    );

    foreach ($ids as $id) {
        $statement->execute([$id]);

        $remaining += (int) $statement->fetchColumn();
    }

    $remainingRecords += $remaining;

    check(
        $remaining === 0,
        "Rollback removed temporary {$table}"
    );
}

//--------------------------------------------------
// Display test summary
//--------------------------------------------------

echo "\n";
echo "==================================================\n";
echo "Test summary\n";
echo "==================================================\n";

echo "Passed:            {$passed}\n";
echo "Failed:            {$failed}\n";
echo "Total:             " . ($passed + $failed) . "\n";
echo "Remaining records: {$remainingRecords}\n";

echo "==================================================\n\n";

exit($failed === 0 ? 0 : 1);
