<?php
declare(strict_types=1);

//--------------------------------------------------
// 3DTilesNederland API Key HTTP Tests (LOCAL)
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
    $f = ['email' => 'api-key-http-' . bin2hex(random_bytes(16)) . '@example.invalid',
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
                '/^api-key-http-[a-f0-9]{32}@example\.invalid$/D',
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
$other = null; $f = null; $csrf = null; $loggedIn = false; $failed = false;
$ch = client();
try {
    $actions = ['list','detail','create','update','deactivate','reactivate','revoke'];
    $posts = array_slice($actions,2);
    foreach ($actions as $action) {
        $url = '/api/keys/'.$action.'.php';
        $method = in_array($action,$posts,true)?'POST':'GET';
        expectResponse(request($ch,$url,$method,$method==='POST'?'{}':null),401,"$action anonymous",'UNAUTHENTICATED');
        expectResponse(request($ch,$url,$method==='POST'?'GET':'POST'),405,"$action wrong method",'METHOD_NOT_ALLOWED');
    }
    if (RateLimiter::countRecent('auth.login_attempt','127.0.0.1',900,$pdo)>7) { throw new RuntimeException('Login rate limit reached; retry after 15 minutes.'); }
    $f = createFixture($pdo);
    echo "Fixture: user {$f['user_id']}, account {$f['account_id']}, email {$f['email']}, user UUID {$f['user_uuid']}, account UUID {$f['account_uuid']}\n";
    $old = expectResponse(request($ch,'/api/account/csrf.php'),200,'Anonymous CSRF')['csrf_token'];
    $login = expectResponse(request($ch,'/api/account/login.php','POST',jsonBody(['email'=>$f['email'],'password'=>$f['password']]),$old),200,'Login');
    $csrf = $login['csrf_token']??null; $loggedIn = true;
    check(is_string($csrf) && preg_match('/\A[a-f0-9]{64}\z/',$csrf)===1 && $csrf!==$old,'CSRF rotated');
    check(($login['user']['id']??null)===$f['user_id'],'Correct authenticated user');
    $id=$f['account_id'];
    $list='/api/keys/list.php?account_id='.$id;
    check(expectResponse(request($ch,$list),200,'Authenticated list')['keys']===[],'Empty account');
    foreach ($posts as $action) {
        $url='/api/keys/'.$action.'.php';
        foreach ([null,str_repeat('z',64),$old] as $i=>$token) {
            expectResponse(request($ch,$url,'POST','{}',$token),403,"$action CSRF case $i",'INVALID_CSRF_TOKEN');
        }
        expectResponse(request($ch,$url,'POST','{}',$csrf),400,"$action missing fields",'INVALID_REQUEST');
    }
    $url='/api/keys/create.php';
    foreach ([['{',400,'INVALID_JSON'],['[]',400,'INVALID_JSON_OBJECT'],['',400,'EMPTY_REQUEST_BODY'],[str_repeat(' ',65537),413,'PAYLOAD_TOO_LARGE']] as [$body,$status,$code]) {
        expectResponse(request($ch,$url,'POST',$body,$csrf),$status,$code,$code);
    }
    expectResponse(request($ch,$url,'POST','{}',$csrf,'text/plain'),415,'Wrong content type','UNSUPPORTED_MEDIA_TYPE');
    foreach ([(string)$id,1.5,true,null,-1,0,[]] as $i=>$bad) {
        expectResponse(request($ch,$url,'POST',jsonBody(['account_id'=>$bad,'name'=>'Test']),$csrf),400,"Invalid JSON account ID $i",'INVALID_REQUEST');
    }
    foreach (['0','-1','1.5','01','999999999999999999999999','abc'] as $bad) {
        expectResponse(request($ch,'/api/keys/list.php?account_id='.rawurlencode($bad)),400,'Invalid GET account ID '.$bad,'INVALID_REQUEST');
    }
    foreach ([['account_id'=>$id,'name'=>true],['account_id'=>$id,'name'=>'Test','description'=>123],['account_id'=>$id,'name'=>'Test','user_id'=>$f['user_id']]] as $i=>$bad) {
        expectResponse(request($ch,$url,'POST',jsonBody($bad),$csrf),400,"Invalid create fields $i",'INVALID_REQUEST');
    }
    expectResponse(request($ch,'/api/keys/detail.php?account_id='.$id.'&uuid=invalid'),400,'Invalid UUID','INVALID_REQUEST');
    check((int)scalar($pdo,'SELECT COUNT(*) FROM api_keys WHERE account_id=?',[$id])===0,'No keys created');
    //--------------------------------------------------
    // Complete HTTP API key lifecycle
    //--------------------------------------------------
    $post = function(string $action, array $body, int $status=200, ?string $code=null) use ($ch,$csrf,$id): array {
        return expectResponse(request($ch,'/api/keys/'.$action.'.php','POST',jsonBody(['account_id'=>$id]+$body),$csrf),$status,'Lifecycle '.$action,$code);
    };
    $created = $post('create',['name'=>'HTTP lifecycle'],201)['key'];
    $rawKey = $created['key'] ?? null;
    check(is_string($rawKey) && preg_match('/\A[A-Za-z0-9_-]{22}\z/',$rawKey)===1,'Original key returned on create');
    $uuid = $created['uuid'];
    $hash = hash('sha256',$rawKey);
    check(!array_key_exists('key_hash',$created) && !str_contains(jsonBody($created),$hash),'Create does not expose hash');
    check($created['key_prefix']===substr($rawKey,0,8),'Key prefix matches');
    check(scalar($pdo,'SELECT key_hash FROM api_keys WHERE account_id=? AND uuid=?',[$id,$uuid])===$hash,'Stored hash matches original key');
    check($created['status']==='active' && $created['sync_version']===1 && $created['synced_version']===0,'Initial key state');
    $safe = function(array $key,string $status,int $version) use ($rawKey,$hash,$uuid): void {
        check(!array_key_exists('key',$key) && !array_key_exists('key_hash',$key) && !str_contains(jsonBody($key),$rawKey) && !str_contains(jsonBody($key),$hash),'Safe key metadata');
        check($key['uuid']===$uuid && $key['status']===$status && $key['sync_version']===$version && $key['synced_version']===0,'Expected key state '.$status.' v'.$version);
    };
    $detail = '/api/keys/detail.php?account_id='.$id.'&uuid='.$uuid;
    $keys = expectResponse(request($ch,$list),200,'Lifecycle list')['keys'];
    check(count($keys)===1,'Exactly one listed key');
    $safe($keys[0],'active',1);
    $safe(expectResponse(request($ch,$detail),200,'Lifecycle detail')['key'],'active',1);
    $meta=['uuid'=>$uuid,'name'=>'Updated HTTP key','description'=>'Lifecycle test','expires_at'=>null];
    $updated=$post('update',$meta)['key'];
    $safe($updated,'active',1);
    check($updated['name']===$meta['name'] && $updated['description']===$meta['description'],'Updated metadata');
    $meta['expires_at']=gmdate('Y-m-d H:i:s',time()+86400*7);
    $updated=$post('update',$meta)['key'];
    $safe($updated,'active',2);
    check($updated['expires_at']===$meta['expires_at'],'Updated expiration');
    foreach ([['deactivate','inactive',3],['deactivate','inactive',3],['reactivate','active',4],['reactivate','active',4],['revoke','revoked',5],['revoke','revoked',5]] as [$action,$state,$version]) {
        $safe($post($action,['uuid'=>$uuid])['key'],$state,$version);
    }
    foreach (['reactivate','deactivate','update'] as $action) {
        $post($action,$action==='update'?$meta:['uuid'=>$uuid],409,'API_KEY_REVOKED');
    }
    $final=expectResponse(request($ch,$detail),200,'Revoked key detail')['key'];
    $safe($final,'revoked',5);
    check(!empty($final['revoked_at']),'Revocation timestamp present');
    check(scalar($pdo,'SELECT key_hash FROM api_keys WHERE account_id=? AND uuid=?',[$id,$uuid])===$hash,'Original hash unchanged');
    unset($rawKey,$hash,$created,$safe);
    //--------------------------------------------------
    // Account isolation, subscription rights and quota
    //--------------------------------------------------
    $other = createFixture($pdo);
    echo "Fixture: user {$other['user_id']}, account {$other['account_id']}, email {$other['email']}, user UUID {$other['user_uuid']}, account UUID {$other['account_uuid']}\n";
    $oid = $other['account_id'];
    expectResponse(request($ch,'/api/keys/list.php?account_id='.$oid),403,'Foreign account list');
    foreach ($posts as $action) {
        expectResponse(request($ch,'/api/keys/'.$action.'.php','POST',jsonBody(['account_id'=>$oid]+($action==='create'?['name'=>'Denied']:($action==='update'?['uuid'=>$uuid,'name'=>'Denied','description'=>null,'expires_at'=>null]:['uuid'=>$uuid]))),$csrf),403,'Foreign account '.$action);
    }
    $pdo->beginTransaction();
    require_once __DIR__.'/../lib/ApiKeyService.php';
    $foreign = ApiKeyService::create($pdo,$other['user_id'],$oid,'1','Foreign fixture key');
    $foreignUuid = $foreign['uuid'];
    unset($foreign);
    $pdo->commit();
    expectResponse(request($ch,'/api/keys/detail.php?account_id='.$id.'&uuid='.$foreignUuid),404,'Foreign key hidden','API_KEY_NOT_FOUND');
    foreach (['update','deactivate','reactivate','revoke'] as $action) {
        $post($action,['uuid'=>$foreignUuid]+($action==='update'?['name'=>'Denied','description'=>null,'expires_at'=>null]:[]),404,'API_KEY_NOT_FOUND');
    }
    check(scalar($pdo,'SELECT status FROM api_keys WHERE account_id=? AND uuid=?',[$oid,$foreignUuid])==='active','Foreign key unchanged');
    $plan = (int)scalar($pdo,"SELECT id FROM subscription_plans WHERE code='DATA'",[]);
    $free = (int)scalar($pdo,"SELECT id FROM subscription_plans WHERE code='FREE'",[]);
    check($plan>0 && $free>0,'Subscription plans exist');
    $pdo->prepare('UPDATE account_subscriptions SET subscription_plan_id=? WHERE account_id=?')->execute([$free,$id]);
    $post('create',['name'=>'Denied FREE'],403,'API_ACCESS_DENIED');
    $pdo->prepare('UPDATE account_subscriptions SET subscription_plan_id=? WHERE account_id=?')->execute([$plan,$id]);
    $limit=(int)scalar($pdo,'SELECT max_api_keys FROM subscription_plans WHERE id=?',[$plan]);
    check($limit>=1 && $limit<=100,'Quota within test bounds');
    $quotaUuids=[];
    for ($i=0;$i<$limit;$i++) {
        $new=$post('create',['name'=>'Quota fixture '.$i],201)['key'];
        $quotaUuids[]=$new['uuid']; unset($new);
    }
    $post('create',['name'=>'Quota exceeded'],409,'API_KEY_QUOTA_EXCEEDED');
    $target=$quotaUuids[0];
    $post('deactivate',['uuid'=>$target]);
    $post('create',['name'=>'Inactive counts'],409,'API_KEY_QUOTA_EXCEEDED');
    $post('reactivate',['uuid'=>$target]);
    $post('revoke',['uuid'=>$target]);
    $new=$post('create',['name'=>'Replacement'],201)['key'];
    $target=$new['uuid']; unset($new);
    check((int)scalar($pdo,"SELECT COUNT(*) FROM api_keys WHERE account_id=? AND status IN ('active','inactive')",[$id])===$limit,'Quota exact after replacement');
    $pdo->prepare('UPDATE account_subscriptions SET current_period_start=UTC_TIMESTAMP()-INTERVAL 30 DAY,current_period_end=UTC_TIMESTAMP()-INTERVAL 1 DAY WHERE account_id=?')->execute([$id]);
    $post('create',['name'=>'Expired subscription'],403,'API_ACCESS_DENIED');
    expectResponse(request($ch,$list),200,'Expired subscription list');
    expectResponse(request($ch,'/api/keys/detail.php?account_id='.$id.'&uuid='.$target),200,'Expired subscription detail');
    $expiredMeta=['uuid'=>$target,'name'=>'Renamed expired subscription','description'=>null,'expires_at'=>null];
    $post('update',$expiredMeta);
    $expiredMeta['expires_at']=gmdate('Y-m-d H:i:s',time()+86400*7);
    $post('update',$expiredMeta,403,'API_ACCESS_DENIED');
    $post('deactivate',['uuid'=>$target]);
    $post('reactivate',['uuid'=>$target],403,'API_ACCESS_DENIED');
    $post('revoke',['uuid'=>$target]);
    //--------------------------------------------------
    // Verify exact lifecycle audit and queue records
    //--------------------------------------------------
    $stmt=$pdo->prepare('SELECT q.sync_version,q.status FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.account_id=? AND k.uuid=? ORDER BY q.sync_version');
    $stmt->execute([$id,$uuid]);
    $rows=$stmt->fetchAll();
    check(array_map('intval',array_column($rows,'sync_version'))===[1,2,3,4,5] && array_column($rows,'status')===array_fill(0,5,'pending'),'Lifecycle queue exact versions');
    $stmt=$pdo->prepare("SELECT event_type FROM audit_log WHERE user_id=? AND entity_type='api_key' AND entity_uuid=? ORDER BY id");
    $stmt->execute([$f['user_id'],$uuid]);
    check($stmt->fetchAll(PDO::FETCH_COLUMN)===['api_key.created','api_key.updated','api_key.updated','api_key.deactivated','api_key.reactivated','api_key.revoked'],'Lifecycle audit exact events');
    check((int)scalar($pdo,'SELECT COUNT(*) FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.account_id=?',[$id])===(int)scalar($pdo,'SELECT SUM(sync_version) FROM api_keys WHERE account_id=?',[$id]),'Account queue count matches versions');
    $pdo->prepare("UPDATE accounts SET status='suspended' WHERE id=?")->execute([$id]);
    expectResponse(request($ch,$list),403,'Suspended account denied');
    $pdo->prepare("UPDATE accounts SET status='active' WHERE id=?")->execute([$id]);
    // Logout regression remains intact; use a fresh session for invalidation.
    expectResponse(request($ch,'/api/account/logout.php','POST','{}',$csrf),200,'Logout');
    $loggedIn=false;
    expectResponse(request($ch,$list),401,'Session rejected after logout','UNAUTHENTICATED');
    $old = expectResponse(request($ch,'/api/account/csrf.php'),200,'New anonymous CSRF')['csrf_token'];
    $login = expectResponse(request($ch,'/api/account/login.php','POST',jsonBody(['email'=>$f['email'],'password'=>$f['password']]),$old),200,'Login for session invalidation');
    $csrf=$login['csrf_token']; $loggedIn=true;
    $pdo->prepare('UPDATE users SET session_version=session_version+1 WHERE id=?')->execute([$f['user_id']]);
    expectResponse(request($ch,$list),401,'Stale session denied','UNAUTHENTICATED');
    $csrf=expectResponse(request($ch,'/api/account/csrf.php'),200,'CSRF after invalidation')['csrf_token'];
    $login=expectResponse(request($ch,'/api/account/login.php','POST',jsonBody(['email'=>$f['email'],'password'=>$f['password']]),$csrf),200,'Login for suspension');
    $csrf=$login['csrf_token'];
    $pdo->prepare("UPDATE users SET status='suspended' WHERE id=?")->execute([$f['user_id']]);
    expectResponse(request($ch,$list),401,'Suspended user denied','UNAUTHENTICATED');
    $csrf=expectResponse(request($ch,'/api/account/csrf.php'),200,'CSRF after suspension')['csrf_token'];
    expectResponse(request($ch,'/api/account/logout.php','POST','{}',$csrf),200,'Final logout');
    $loggedIn=false;

} catch (Throwable $e) {
    $failed=true;
    fwrite(STDERR, 'Test failed: '.($e instanceof RuntimeException && !($e instanceof PDOException) ? $e->getMessage() : get_class($e)).PHP_EOL);
} finally {
    if ($loggedIn && is_string($csrf)) {
        try { expectResponse(request($ch,'/api/account/logout.php','POST','{}',$csrf),200,'Cleanup logout'); }
        catch (Throwable $e) { $failed=true; fwrite(STDERR,"Cleanup logout failed.\n"); }
    }
    curl_close($ch);
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    if ($other!==null) {
        try { cleanupTestUser($pdo,$other); check(true,'Second fixture cleanup committed'); }
        catch (Throwable $e) { $failed=true; fwrite(STDERR,"Second fixture cleanup failed; inspect fixture IDs above.\n"); }
    }
    if ($f!==null) {
        try { cleanupTestUser($pdo,$f); check(true,'Fixture cleanup committed'); }
        catch (Throwable $e) { $failed=true; fwrite(STDERR,"Cleanup failed; inspect fixture IDs above.\n"); }
    }
}
echo "\nPassed: $passed\nResult: ".($failed?'FAILED':'OK').PHP_EOL;
exit($failed?1:0);
