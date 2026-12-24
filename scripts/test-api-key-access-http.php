<?php
declare(strict_types=1);

//--------------------------------------------------
// 3DTilesNederland API Key Access HTTP Tests (LOCAL)
//--------------------------------------------------

if (PHP_SAPI !== 'cli' || getenv('MIGRATION_ENV') !== 'local') { exit(1); }
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/Uuid.php';
require_once __DIR__ . '/../lib/RateLimiter.php';
$pdo = database_pdo();
if (getenv('APP_ENV') !== 'local' || $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'u310942610_3dtiles_local') { throw new RuntimeException('LOCAL only.'); }
$passed = 0;
function check(bool $ok, string $label): void {
    global $passed;
    if (!$ok) { throw new RuntimeException($label . ': FAILED'); }
    ++$passed;
    echo "[PASS] $label\n";
}
function scalar(PDO $pdo, string $sql, array $params): mixed {
    $stmt = $pdo->prepare($sql); $stmt->execute($params); return $stmt->fetchColumn();
}

function createFixture(PDO $pdo): array {
    $f = ['email' => 'api-key-access-http-' . bin2hex(random_bytes(16)) . '@example.invalid',
          'user_uuid' => Uuid::v4(), 'account_uuid' => Uuid::v4()];
    $f['password'] = bin2hex(random_bytes(24));
    $pdo->beginTransaction();
    try {
        $plan = scalar($pdo, "SELECT id FROM subscription_plans WHERE code='DATA' AND active=1 AND api_access_enabled=1", []);
        if (!$plan) { throw new RuntimeException('DATA plan missing.'); }
        $pdo->prepare("INSERT INTO users (uuid,email,status,email_verified_at,session_version) VALUES (?,?,'active',UTC_TIMESTAMP(),1)")->execute([$f['user_uuid'],$f['email']]);
        $f['user_id'] = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($f['password'], PASSWORD_BCRYPT), $f['user_id']]);
        $pdo->prepare("INSERT INTO user_identities (user_id,provider,provider_user_id,email) VALUES (?,'local',?,?)")->execute([$f['user_id'],$f['user_uuid'],$f['email']]);
        $pdo->prepare("INSERT INTO accounts (uuid,name,account_type,status) VALUES (?,'API key HTTP test','personal','active')")->execute([$f['account_uuid']]);
        $f['account_id'] = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO account_members (account_id,user_id,role) VALUES (?,?,'owner')")->execute([$f['account_id'],$f['user_id']]);
        $pdo->prepare("INSERT INTO account_subscriptions (account_id,subscription_plan_id,status,current_period_start,current_period_end) VALUES (?,?,'active',UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()+INTERVAL 30 DAY)")->execute([$f['account_id'],$plan]);
        $pdo->commit();
        return $f;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}

function cleanupTestUser(PDO $pdo, array $fixture): void
{
    $userId = $fixture['user_id'];
    $accountId = $fixture['account_id'];

    $pdo->beginTransaction();

    try {

        //--------------------------------------------------
        // Validate exact user and account ownership
        //--------------------------------------------------

        $statement = $pdo->prepare(
            'SELECT uuid, email FROM users
             WHERE id = ? FOR UPDATE'
        );

        $statement->execute([$userId]);

        $user = $statement->fetch();

        if (
            !$user ||
            $user['uuid'] !== $fixture['user_uuid'] ||
            $user['email'] !== $fixture['email'] ||
            !preg_match(
                '/^api-key-access-http-[a-f0-9]{32}@example\.invalid$/D',
                $user['email']
            )
        ) {
            throw new RuntimeException('Unsafe user cleanup.');
        }

        $statement = $pdo->prepare(
            'SELECT uuid, account_type FROM accounts
             WHERE id = ? FOR UPDATE'
        );

        $statement->execute([$accountId]);

        $account = $statement->fetch();

        if (
            !$account ||
            $account['uuid'] !== $fixture['account_uuid'] ||
            $account['account_type'] !== 'personal'
        ) {
            throw new RuntimeException('Unsafe account cleanup.');
        }

        $statement = $pdo->prepare(
            'SELECT user_id, account_id, role
             FROM account_members
             WHERE account_id = ? OR user_id = ?
             FOR UPDATE'
        );

        $statement->execute([$accountId, $userId]);

        $members = $statement->fetchAll();

        if (
            count($members) !== 1 ||
            (int)$members[0]['user_id'] !== $userId ||
            (int)$members[0]['account_id'] !== $accountId ||
            $members[0]['role'] !== 'owner'
        ) {
            throw new RuntimeException('Unexpected account membership.');
        }

        //--------------------------------------------------
        // Reject unexpected commercial dependencies
        //--------------------------------------------------

        $dependencies = [
            [
                'SELECT COUNT(*) FROM api_keys
                 WHERE (account_id = ? AND (created_by_user_id IS NULL OR created_by_user_id <> ?))
                    OR (created_by_user_id = ? AND account_id <> ?)',
                [$accountId, $userId, $userId, $accountId]
            ],
            [
                'SELECT COUNT(*) FROM api_usage_daily
                 WHERE account_id = ?',
                [$accountId]
            ],
            [
                'SELECT COUNT(*) FROM stripe_webhook_events
                 WHERE account_id = ?',
                [$accountId]
            ]
        ];

        foreach ($dependencies as [$sql, $params]) {

            if ((int)scalar($pdo, $sql, $params) !== 0) {
                throw new RuntimeException(
                    'Unexpected commercial dependencies.'
                );
            }
        }

        //--------------------------------------------------
        // Delete only records belonging to this fixture
        //--------------------------------------------------

        $keys = $pdo->prepare('SELECT id, uuid FROM api_keys WHERE account_id = ? FOR UPDATE');
        $keys->execute([$accountId]);
        $keyRows = $keys->fetchAll();
        $deletions = [];
        foreach ($keyRows as $key) {
            foreach (['api_key_sync_queue', 'api_key_origins', 'api_key_datasets'] as $table) {
                $deletions[] = ["DELETE FROM $table WHERE api_key_id = ?", [$key['id']]];
            }
            $deletions[] = ["DELETE FROM audit_log WHERE entity_type = 'api_key' AND entity_uuid = ?", [$key['uuid']]];
            $deletions[] = ['DELETE FROM api_keys WHERE id = ? AND account_id = ?', [$key['id'], $accountId]];
        }
        $deletions = array_merge($deletions, [
            [
                'DELETE FROM audit_log
                 WHERE user_id = ?
                    OR (entity_type = ? AND entity_uuid = ?)
                    OR (entity_type = ? AND entity_uuid = ?)',
                [
                    $userId,
                    'user',
                    $fixture['user_uuid'],
                    'account',
                    $fixture['account_uuid']
                ]
            ],
            [
                'DELETE FROM auth_tokens WHERE user_id = ?',
                [$userId]
            ],
            [
                'DELETE FROM user_identities WHERE user_id = ?',
                [$userId]
            ],
            [
                'DELETE FROM account_subscriptions WHERE account_id = ?',
                [$accountId]
            ],
            [
                'DELETE FROM account_members
                 WHERE account_id = ? AND user_id = ?',
                [$accountId, $userId]
            ],
            [
                'DELETE FROM accounts WHERE id = ? AND uuid = ?',
                [$accountId, $fixture['account_uuid']]
            ],
            [
                'DELETE FROM users WHERE id = ? AND uuid = ?',
                [$userId, $fixture['user_uuid']]
            ]
        ]);

        $removed = 0;

        foreach ($deletions as [$sql, $params]) {

            $statement = $pdo->prepare($sql);
            $statement->execute($params);

            $removed += $statement->rowCount();
        }

        //--------------------------------------------------
        // Verify cleanup before commit
        //--------------------------------------------------

        $checks = [
            ['api_keys', 'account_id', $accountId],
            ['users', 'id', $userId],
            ['accounts', 'id', $accountId],
            ['auth_tokens', 'user_id', $userId],
            ['user_identities', 'user_id', $userId],
            ['account_members', 'user_id', $userId],
            ['account_members', 'account_id', $accountId],
            ['account_subscriptions', 'account_id', $accountId],
            ['audit_log', 'user_id', $userId]
        ];

        foreach ($checks as [$table, $column, $id]) {

            if ((int)scalar(
                $pdo,
                "SELECT COUNT(*) FROM $table WHERE $column = ?",
                [$id]
            ) !== 0) {
                throw new RuntimeException('Incomplete cleanup.');
            }
        }

        foreach ($keyRows as $key) {
            foreach (['api_key_sync_queue', 'api_key_origins', 'api_key_datasets'] as $table) {
                if ((int)scalar($pdo, "SELECT COUNT(*) FROM $table WHERE api_key_id = ?", [$key['id']]) !== 0) {
                    throw new RuntimeException('Incomplete key dependency cleanup.');
                }
            }
            if ((int)scalar($pdo, "SELECT COUNT(*) FROM audit_log WHERE entity_type = 'api_key' AND entity_uuid = ?", [$key['uuid']]) !== 0) {
                throw new RuntimeException('Incomplete key audit cleanup.');
            }
        }
        $pdo->commit();

        echo "Cleanup: OK ($removed records removed)\n";

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        fwrite(
            STDERR,
            "Cleanup failed for user $userId, account $accountId.\n"
        );

        throw $e;
    }
}



//--------------------------------------------------
// HTTP client with isolated in-memory cookies
//--------------------------------------------------
function client(): CurlHandle {
    $ch = curl_init();
    curl_setopt_array($ch, [CURLOPT_COOKIEFILE=>'', CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROXY=>'', CURLOPT_CONNECTTIMEOUT=>5,
        CURLOPT_TIMEOUT=>30, CURLOPT_PROTOCOLS=>CURLPROTO_HTTP]);
    return $ch;
}
function request(CurlHandle $ch, string $path, string $method='GET', ?string $body=null, ?string $csrf=null, string $type='application/json'): array {
    $headers = ['Accept: application/json', 'Content-Type: '.$type];
    if ($csrf !== null) { $headers[] = 'X-CSRF-Token: '.$csrf; }
    curl_setopt_array($ch, [CURLOPT_URL=>'http://127.0.0.1:8080'.$path,
        CURLOPT_POSTFIELDS=>$body, CURLOPT_HTTPGET=>$method==='GET',
        CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_HTTPHEADER=>$headers]);
    $raw = curl_exec($ch);
    if ($raw === false) { throw new RuntimeException('HTTP transport failed.'); }
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $data = json_decode($raw, true);
    if (!is_array($data)) { throw new RuntimeException('Non-JSON HTTP response, status '.$status); }
    return [$status,$data];
}
function expectResponse(array $r, int $status, string $label, ?string $code=null): array {
    check($r[0]===$status && ($r[1]['ok']??null)===($status<400) && ($code===null || ($r[1]['error']['code']??null)===$code), $label.' (HTTP '.$r[0].', expected '.$status.')');
    return $r[1]['data']??[];
}
function jsonBody(array $data): string { return json_encode($data, JSON_THROW_ON_ERROR); }

//--------------------------------------------------
// Authentication and request validation
//--------------------------------------------------
$other=null; $f=null; $dataset=null; $csrf=null; $loggedIn=false; $failed=false;
$ch=client();
function execute(PDO $pdo,string $sql,array $args): void { $pdo->prepare($sql)->execute($args); }
function createDataset(PDO $pdo,int $plan): array {
    $uuid=Uuid::v4(); $code='access_http_'.str_replace('-','',$uuid); $vuuid=Uuid::v4();
    $pdo->beginTransaction();
    try {
        execute($pdo,'INSERT INTO datasets (uuid,code,name,status) VALUES (?,?,?,?)',[$uuid,$code,jsonBody(['nl'=>'Test','en'=>'Test']),'active']);
        $id=(int)$pdo->lastInsertId();
        execute($pdo,'INSERT INTO dataset_versions (uuid,dataset_id,version,storage_prefix,status,published_at) VALUES (?,?,?,?,?,UTC_TIMESTAMP())',[$vuuid,$id,'1',$code.'/current','published']);
        $vid=(int)$pdo->lastInsertId();
        execute($pdo,'UPDATE datasets SET current_version_id=? WHERE id=?',[$vid,$id]);
        execute($pdo,'INSERT INTO subscription_plan_datasets (subscription_plan_id,dataset_id) VALUES (?,?)',[$plan,$id]);
        $pdo->commit(); return compact('uuid','code','id','vid','vuuid','plan');
    } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function cleanupDataset(PDO $pdo,array $d): void {
    $pdo->beginTransaction();
    try {
        if($d['code']!=='access_http_'.str_replace('-','',$d['uuid']) || (int)scalar($pdo,'SELECT COUNT(*) FROM datasets WHERE id=? AND uuid=? AND code=? AND current_version_id=?',[$d['id'],$d['uuid'],$d['code'],$d['vid']])!==1 || (int)scalar($pdo,'SELECT COUNT(*) FROM dataset_versions WHERE dataset_id=?',[$d['id']])!==1 || (int)scalar($pdo,'SELECT COUNT(*) FROM dataset_versions WHERE id=? AND uuid=? AND dataset_id=?',[$d['vid'],$d['vuuid'],$d['id']])!==1 || (int)scalar($pdo,'SELECT COUNT(*) FROM api_key_datasets WHERE dataset_id=?',[$d['id']])!==0 || (int)scalar($pdo,'SELECT COUNT(*) FROM subscription_plan_datasets WHERE dataset_id=? AND subscription_plan_id<>?',[$d['id'],$d['plan']])!==0) throw new RuntimeException('Unsafe dataset cleanup.');
        execute($pdo,'DELETE FROM subscription_plan_datasets WHERE dataset_id=? AND subscription_plan_id=?',[$d['id'],$d['plan']]);
        execute($pdo,'UPDATE datasets SET current_version_id=NULL WHERE id=?',[$d['id']]);
        execute($pdo,'DELETE FROM dataset_versions WHERE id=? AND uuid=?',[$d['vid'],$d['vuuid']]);
        execute($pdo,'DELETE FROM datasets WHERE id=? AND uuid=?',[$d['id'],$d['uuid']]);
        $pdo->commit(); check(true,'Dataset cleanup committed');
    } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
try {
    $kinds=['origins'=>'origin','datasets'=>'dataset_code'];
    foreach($kinds as $kind=>$field) foreach(['list','add','remove'] as $action) {
        $url="/api/keys/$kind/$action.php"; $read=$action==='list';
        expectResponse(request($ch,$url,$read?'GET':'POST',$read?null:'{}'),401,"$kind $action anonymous",'UNAUTHENTICATED');
        expectResponse(request($ch,$url,$read?'POST':'GET'),405,"$kind $action wrong method",'METHOD_NOT_ALLOWED');
    }
    if(RateLimiter::countRecent('auth.login_attempt','127.0.0.1',900,$pdo)>7) throw new RuntimeException('Login rate limit reached; retry after 15 minutes.');
    $f=createFixture($pdo); $other=createFixture($pdo);
    foreach([$f,$other] as $fixture) echo 'Fixture: '.jsonBody(array_diff_key($fixture,['password'=>true])).PHP_EOL;
    $id=$f['account_id']; $plan=(int)scalar($pdo,"SELECT id FROM subscription_plans WHERE code='DATA'",[]); $free=(int)scalar($pdo,"SELECT id FROM subscription_plans WHERE code='FREE'",[]);
    $dataset=createDataset($pdo,$plan); echo 'Dataset: '.jsonBody($dataset).PHP_EOL;
    $code=$dataset['code'];
    $old=expectResponse(request($ch,'/api/account/csrf.php'),200,'Anonymous CSRF')['csrf_token'];
    $login=expectResponse(request($ch,'/api/account/login.php','POST',jsonBody(['email'=>$f['email'],'password'=>$f['password']]),$old),200,'Login');
    $csrf=$login['csrf_token']; $loggedIn=true; check($csrf!==$old && $login['user']['id']===$f['user_id'],'Authenticated fixture and rotated CSRF');
    $key=expectResponse(request($ch,'/api/keys/create.php','POST',jsonBody(['account_id'=>$id,'name'=>'Access HTTP fixture']),$csrf),201,'Create fixture key')['key']; $uuid=$key['uuid']; unset($key);
    require_once __DIR__.'/../lib/ApiKeyService.php';
    $pdo->beginTransaction(); $foreign=ApiKeyService::create($pdo,$other['user_id'],$other['account_id'],'1','Foreign fixture'); $foreignUuid=$foreign['uuid']; unset($foreign); $pdo->commit();
    $base=['account_id'=>$id,'uuid'=>$uuid];
    $read=function(string $kind,int $status=200,?string $error=null,array $override=[]) use($ch,$base) { return expectResponse(request($ch,"/api/keys/$kind/list.php?".http_build_query($override+$base)),$status,"$kind list",$error); };
    $post=function(string $kind,string $action,mixed $value,int $status=200,?string $error=null,array $override=[]) use($ch,$base,&$csrf,$kinds) { return expectResponse(request($ch,"/api/keys/$kind/$action.php",'POST',jsonBody($override+$base+[$kinds[$kind]=>$value]),$csrf),$status,"$kind $action",$error); };
    $state=function() use($pdo,$id,$uuid) { return [(int)scalar($pdo,'SELECT sync_version FROM api_keys WHERE account_id=? AND uuid=?',[$id,$uuid]),(int)scalar($pdo,'SELECT COUNT(*) FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.uuid=?',[$uuid]),(int)scalar($pdo,"SELECT COUNT(*) FROM audit_log WHERE entity_type='api_key' AND entity_uuid=?",[$uuid])]; };
    $initial=$state();
    foreach($kinds as $kind=>$field) {
        $r=$read($kind); check($r[$kind]===[],"$kind initially empty");
        if($kind==='origins') { require_once __DIR__.'/../lib/OriginValidator.php'; check($r['presets']===OriginValidator::getPresets(),'Exact origin presets'); }
        if ($kind === 'datasets') {
            $catalog = $r['available'] ?? [];
            check(in_array($code, array_column($catalog, 'code'), true), 'Published entitled dataset in catalog');
            foreach ($catalog as $item) {
                check(array_keys($item) === ['code', 'entrypoint'], 'Catalog exposes only code and entrypoint');
            }
        }
        $read($kind,404,'API_KEY_NOT_FOUND',['uuid'=>$foreignUuid]); $read($kind,403,'ACCESS_DENIED',['account_id'=>$other['account_id']]);
        foreach(['add','remove'] as $action) {
            $url="/api/keys/$kind/$action.php"; $value=$kind==='origins'?'https://example.com':$code;
            foreach([null,str_repeat('z',64),$old] as $token) expectResponse(request($ch,$url,'POST',jsonBody($base+[$field=>$value]),$token),403,'CSRF rejected','INVALID_CSRF_TOKEN');
            expectResponse(request($ch,$url,'POST','{}',$csrf),400,'Missing fields','INVALID_REQUEST');
            foreach([['{',400,'INVALID_JSON'],['[]',400,'INVALID_JSON_OBJECT'],['',400,'EMPTY_REQUEST_BODY'],[str_repeat(' ',65537),413,'PAYLOAD_TOO_LARGE']] as [$body,$status,$error]) expectResponse(request($ch,$url,'POST',$body,$csrf),$status,$error,$error);
            expectResponse(request($ch,$url,'POST','{}',$csrf,'text/plain'),415,'Wrong content type','UNSUPPORTED_MEDIA_TYPE');
            foreach([null,true,123,[],'*'] as $bad) $post($kind,$action,$bad,400,'INVALID_REQUEST');
            $post($kind,$action,$value,400,'INVALID_REQUEST',['account_id'=>(string)$id]);
            $post($kind,$action,$value,400,'INVALID_REQUEST',['uuid'=>'invalid']);
            $post($kind,$action,$value,400,'INVALID_REQUEST',['user_id'=>$f['user_id']]);
            $post($kind,$action,$value,404,'API_KEY_NOT_FOUND',['uuid'=>$foreignUuid]);
            $post($kind,$action,$value,403,'ACCESS_DENIED',['account_id'=>$other['account_id']]);
        }
    }
    check($state()===$initial,'Rejected requests and reads leave state unchanged');
    $origin='https://example.com';
    foreach(['origins'=>$origin,'datasets'=>$code] as $kind=>$value) {
        $before=$state(); $input=$kind==='origins'?'HTTPS://EXAMPLE.COM/':strtoupper($value);
        check($post($kind,'add',$input)[$kind]===[$value],'Canonical assignment');
        check($state()===array_map(fn($v)=>$v+1,$before),'One version queue and audit increment');
        $before=$state(); $post($kind,'add',$value); check($state()===$before,'Duplicate addition no-op');
        check($read($kind)[$kind]===[$value],'Assignment visible');
        check($post($kind,'remove',$value)[$kind]===[],'Assignment removed');
        check($state()===array_map(fn($v)=>$v+1,$before),'Removal increments exactly once');
        $before=$state(); $post($kind,'remove',$value); check($state()===$before,'Duplicate removal no-op');
    }
    $limit=(int)scalar($pdo,'SELECT max_origins_per_key FROM subscription_plans WHERE id=?',[$plan]); check($limit>=1 && $limit<=100,'Origin quota within test bounds');
    for($i=0;$i<$limit;$i++) $post('origins','add',"https://slot$i.example.com");
    $before=$state(); $post('origins','add',$origin,409,'ORIGIN_QUOTA_EXCEEDED'); $post('origins','add','https://slot0.example.com'); check($state()===$before,'Quota and duplicate preserve state');
    for($i=0;$i<$limit;$i++) $post('origins','remove',"https://slot$i.example.com");
    $post('datasets','add','unknown_'.bin2hex(random_bytes(8)),403,'DATASET_ACCESS_DENIED');
    execute($pdo,"UPDATE datasets SET status='inactive' WHERE id=?",[$dataset['id']]); $post('datasets','add',$code,403,'DATASET_ACCESS_DENIED');
    check(!in_array($code, array_column($read('datasets')['available'], 'code'), true), 'Inactive dataset absent from catalog');
    execute($pdo,"UPDATE datasets SET status='active' WHERE id=?",[$dataset['id']]);
    $post('origins','add',$origin); $post('datasets','add',$code);
    foreach([$free,$plan] as $p) {
        execute($pdo,'UPDATE account_subscriptions SET subscription_plan_id=? WHERE account_id=?',[$p,$id]);
        if($p===$plan) execute($pdo,'UPDATE account_subscriptions SET current_period_start=UTC_TIMESTAMP()-INTERVAL 30 DAY,current_period_end=UTC_TIMESTAMP()-INTERVAL 1 DAY WHERE account_id=?',[$id]);
        foreach(['origins'=>$origin,'datasets'=>$code] as $kind=>$value) { $read($kind); $post($kind,'add',$value); $post($kind,'remove',$value); $post($kind,'add',$value,403,'API_ACCESS_DENIED'); }
        if($p===$free) { execute($pdo,'UPDATE account_subscriptions SET subscription_plan_id=? WHERE account_id=?',[$plan,$id]); $post('origins','add',$origin); $post('datasets','add',$code); }
    }
    execute($pdo,'UPDATE account_subscriptions SET current_period_start=UTC_TIMESTAMP()-INTERVAL 1 DAY,current_period_end=UTC_TIMESTAMP()+INTERVAL 30 DAY WHERE account_id=?',[$id]);
    expectResponse(request($ch,'/api/keys/deactivate.php','POST',jsonBody($base),$csrf),200,'Deactivate');
    $post('origins','add',$origin); $post('datasets','add',$code);
    execute($pdo,'UPDATE api_keys SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 DAY WHERE account_id=? AND uuid=?',[$id,$uuid]);
    foreach(['origins'=>$origin,'datasets'=>$code] as $kind=>$value) { $post($kind,'remove',$value); $post($kind,'add',$value,409,'API_KEY_EXPIRED'); }
    expectResponse(request($ch,'/api/keys/revoke.php','POST',jsonBody($base),$csrf),200,'Revoke');
    foreach(['origins'=>$origin,'datasets'=>$code] as $kind=>$value) { $read($kind); $post($kind,'add',$value,409,'API_KEY_REVOKED'); $post($kind,'remove',$value,409,'API_KEY_REVOKED'); }
    [$v,$q,$a]=$state(); check($v===$q && $v===$a,'Version queue and audit totals match');
    $stmt=$pdo->prepare('SELECT q.sync_version,q.status FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.uuid=? ORDER BY q.sync_version'); $stmt->execute([$uuid]); $rows=$stmt->fetchAll();
    check(array_map('intval',array_column($rows,'sync_version'))===range(1,$v) && array_column($rows,'status')===array_fill(0,$v,'pending'),'Contiguous pending versions');
    execute($pdo,"UPDATE accounts SET status='suspended' WHERE id=?",[$id]); foreach($kinds as $kind=>$field) $read($kind,403,'ACCESS_DENIED'); execute($pdo,"UPDATE accounts SET status='active' WHERE id=?",[$id]);
    expectResponse(request($ch,'/api/account/logout.php','POST','{}',$csrf),200,'Logout'); $loggedIn=false;
    foreach($kinds as $kind=>$field) $read($kind,401,'UNAUTHENTICATED');
    $token=expectResponse(request($ch,'/api/account/csrf.php'),200,'New CSRF')['csrf_token'];
    $login=expectResponse(request($ch,'/api/account/login.php','POST',jsonBody(['email'=>$f['email'],'password'=>$f['password']]),$token),200,'Login for invalidation'); $csrf=$login['csrf_token']; $loggedIn=true;
    execute($pdo,'UPDATE users SET session_version=session_version+1 WHERE id=?',[$f['user_id']]); foreach($kinds as $kind=>$field) $read($kind,401,'UNAUTHENTICATED');
    $csrf=expectResponse(request($ch,'/api/account/csrf.php'),200,'CSRF after invalidation')['csrf_token'];
    expectResponse(request($ch,'/api/account/logout.php','POST','{}',$csrf),200,'Final logout'); $loggedIn=false;
} catch(Throwable $e) { $failed=true; fwrite(STDERR,'Test failed: '.($e instanceof RuntimeException && !($e instanceof PDOException)?$e->getMessage():get_class($e)).PHP_EOL); }
finally {
    if($loggedIn && is_string($csrf)) { try { expectResponse(request($ch,'/api/account/logout.php','POST','{}',$csrf),200,'Cleanup logout'); } catch(Throwable $e) { $failed=true; } }
    curl_close($ch); if($pdo->inTransaction()) $pdo->rollBack();
    foreach([$other,$f] as $fixture) if($fixture!==null) { try { cleanupTestUser($pdo,$fixture); check(true,'Account cleanup committed'); } catch(Throwable $e) { $failed=true; fwrite(STDERR,"Account cleanup failed; inspect fixture IDs.\n"); } }
    if($dataset!==null) { try { cleanupDataset($pdo,$dataset); } catch(Throwable $e) { $failed=true; fwrite(STDERR,"Dataset cleanup failed; inspect fixture IDs.\n"); } }
}
echo "\nPassed: $passed\nResult: ".($failed?'FAILED':'OK').PHP_EOL; exit($failed?1:0);
