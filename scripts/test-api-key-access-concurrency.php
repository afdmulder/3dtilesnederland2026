<?php

declare(strict_types=1);

//--------------------------------------------------
// 3DTilesNederland API Key Concurrency Tests - Fixture Validation
//--------------------------------------------------

if (PHP_SAPI !== 'cli') { exit(1); }
if (getenv('MIGRATION_ENV') !== 'local') { exit(1); }
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/Uuid.php';
require_once __DIR__ . '/../lib/AccountAuthorization.php';
require_once __DIR__ . '/../lib/SubscriptionService.php';
require_once __DIR__ . '/../lib/ApiKeyService.php';
require_once __DIR__ . '/../lib/ApiKeyAccessService.php';

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$pdo = database_pdo();
if (getenv('APP_ENV') !== 'local' ||
    $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'u310942610_3dtiles_local') {
    throw new RuntimeException('LOCAL only.');
}
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 15');
$passed = 0;
function check(bool $ok, string $label): void {
    global $passed;
    if (!$ok) { throw new RuntimeException($label . ': FAILED'); }
    ++$passed;
    echo "[PASS] $label\n";
}
function scalar(PDO $pdo, string $sql, array $params): mixed {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchColumn();
}

//--------------------------------------------------
// Independent quota worker
//--------------------------------------------------

if (($argv[1] ?? '') === '--worker') {
    try {
        echo "READY\n"; fflush(STDOUT);
        $f = json_decode(fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
        if (!preg_match('/^api-key-access-concurrency-[a-f0-9]{32}@example\.invalid$/D', $f['email']) ||
            (int)scalar($pdo, "SELECT COUNT(*) FROM users u JOIN account_members m ON m.user_id=u.id JOIN accounts a ON a.id=m.account_id WHERE u.id=? AND u.uuid=? AND u.email=? AND a.id=? AND a.uuid=? AND a.account_type='personal' AND m.role='owner'", [$f['user_id'], $f['user_uuid'], $f['email'], $f['account_id'], $f['account_uuid']]) !== 1) {
            throw new RuntimeException('Invalid fixture.');
        }
        $pdo->beginTransaction();
        echo "START\n"; fflush(STDOUT);
        try {
            $operation = $f['operation'] ?? 'create';
            $result = runMutation($pdo, $f, $operation);
            unset($result);
            $pdo->commit();
            echo "SUCCESS\n";
        } catch (DomainException $e) {
            $pdo->rollBack();
            echo match ($e->getMessage()) {
                'API key origin quota exceeded.' => "QUOTA_EXCEEDED\n",
                'Revoked API keys cannot be modified.' => "REVOKED\n",
                default => throw $e
            };
        }
        exit(0);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        fwrite(STDERR, 'Worker error: ' . get_class($e) . ' code=' . $e->getCode() . PHP_EOL);
        exit(1);
    }
}

function readWorkerLine($pipe, int $seconds): ?string {
    stream_set_timeout($pipe, $seconds);
    $line = fgets($pipe);
    return $line === false ? null : trim($line);
}

function createFixture(PDO $pdo): array {
    $f = ['email' => 'api-key-access-concurrency-' . bin2hex(random_bytes(16)) . '@example.invalid',
          'user_uuid' => Uuid::v4(), 'account_uuid' => Uuid::v4()];
    $pdo->beginTransaction();
    try {
        $plan = scalar($pdo, "SELECT id FROM subscription_plans WHERE code='DATA' AND active=1 AND api_access_enabled=1",[]);
        if (!$plan) { throw new RuntimeException('DATA plan missing.'); }
        $pdo->prepare("INSERT INTO users (uuid,email,status,email_verified_at,session_version) VALUES (?,?,'active',UTC_TIMESTAMP(),1)")->execute([$f['user_uuid'],$f['email']]);
        $f['user_id'] = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO accounts (uuid,name,account_type,status) VALUES (?,'API key concurrency test','personal','active')")->execute([$f['account_uuid']]);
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
                '/^api-key-access-concurrency-[a-f0-9]{32}@example\.invalid$/D',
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
// Access mutations and committed dataset fixtures
//--------------------------------------------------
function runMutation(PDO $pdo, array $f, string $operation): array {
    if ((int)scalar($pdo,'SELECT COUNT(*) FROM api_keys WHERE account_id=? AND uuid=? AND created_by_user_id=?',[$f['account_id'],$f['key_uuid'],$f['user_id']]) !== 1) {
        throw new RuntimeException('Invalid fixture key.');
    }
    $args=[$pdo,$f['user_id'],$f['account_id'],'1',$f['key_uuid']];
    if ($operation==='revoke') return ApiKeyService::revoke(...$args);
    if (!in_array($operation,['addOrigin','removeOrigin','addDataset','removeDataset'],true)) throw new RuntimeException('Invalid operation.');
    if (str_ends_with($operation,'Dataset') && !preg_match('/^access_race_[a-f0-9]{32}$/D',$f['value'])) throw new RuntimeException('Invalid dataset fixture.');
    return ApiKeyAccessService::$operation(...array_merge($args,[$f['value']]));
}
function state(PDO $pdo,array $f): array {
    $args=[$pdo,$f['user_id'],$f['account_id'],'1',$f['key_uuid']];
    $k=ApiKeyService::getByUuid(...$args);
    return ['version'=>$k['sync_version'],'synced'=>$k['synced_version'],'status'=>$k['status'],
        'origins'=>ApiKeyAccessService::getOrigins(...$args),'datasets'=>ApiKeyAccessService::getDatasets(...$args),
        'queue'=>(int)scalar($pdo,'SELECT COUNT(*) FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.uuid=?',[$f['key_uuid']]),
        'audit'=>(int)scalar($pdo,"SELECT COUNT(*) FROM audit_log WHERE entity_type='api_key' AND entity_uuid=?",[$f['key_uuid']])];
}
function mutate(PDO $pdo,array $f,string $op,string $value): void {
    $pdo->beginTransaction();
    try { runMutation($pdo,$f+['value'=>$value],$op); $pdo->commit(); }
    catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function race(PDO $pdo,string $label,array $a,array $b,string $opA,string $valA,string $opB,string $valB,string $expected,int $deltaA,int $deltaB,bool $rollback=false,bool $independent=false): void {
    echo "\n$label\n";
    $same=$a['key_uuid']===$b['key_uuid'];
    $beforeA=state($pdo,$a); $beforeB=state($pdo,$b);
    $process=proc_open([PHP_BINARY,__FILE__,'--worker'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Worker startup failed.');
    try {
        check(readWorkerLine($pipes[1],60)==='READY',"$label worker ready");
        $pdo->beginTransaction();
        runMutation($pdo,$a+['value'=>$valA],$opA);
        $payload=json_encode($b+['operation'=>$opB,'value'=>$valB],JSON_THROW_ON_ERROR).PHP_EOL;
        if(fwrite($pipes[0],$payload)!==strlen($payload))throw new RuntimeException('Worker input failed.');
        fflush($pipes[0]);
        check(readWorkerLine($pipes[1],10)==='START',"$label worker started");
        if($independent){check(readWorkerLine($pipes[1],8)===$expected,"$label independent commit");}
        else {$r=[$pipes[1]];$w=null;$e=null;$ready=stream_select($r,$w,$e,1);if($same)check($ready===0,"$label worker waits");else {check($ready!==false,"$label worker observed");if($ready===1){check(readWorkerLine($pipes[1],2)===$expected,"$label early worker result");$independent=true;}}}
        if($rollback)$pdo->rollBack();else $pdo->commit();
        if(!$independent)check(readWorkerLine($pipes[1],20)===$expected,"$label worker result");
        $deadline=microtime(true)+10;
        do {$st=proc_get_status($process);if(!$st['running'])break;if(microtime(true)>$deadline)throw new RuntimeException('Worker exit timeout.');usleep(10000);}while(true);
        check($st['exitcode']===0 && stream_get_contents($pipes[2])==='',"$label worker clean exit");
    }finally{if($pdo->inTransaction())$pdo->rollBack();proc_terminate($process,9);foreach($pipes as $p)fclose($p);proc_close($process);}
    $expectedA=$beforeA;$expectedB=$beforeB;
    $apply=static function(array &$s,string $op,string $v,int $delta):void{
        if(!$delta)return;
        foreach(['version','queue','audit'] as $field)$s[$field]+=$delta;
        if($op==='revoke'){$s['status']='revoked';return;}
        $field=str_ends_with($op,'Origin')?'origins':'datasets';
        if(str_starts_with($op,'add'))$s[$field][]=$v;else $s[$field]=array_values(array_diff($s[$field],[$v]));
        sort($s[$field],SORT_STRING);
    };
    $apply($expectedA,$opA,$valA,$deltaA);
    if($same)$apply($expectedA,$opB,$valB,$deltaB);else $apply($expectedB,$opB,$valB,$deltaB);
    check(state($pdo,$a)===$expectedA,"$label exact parent final state");
    if(!$same)check(state($pdo,$b)===$expectedB,"$label exact child final state");
    foreach($same?[$a]:[$a,$b] as $f){
        $s=state($pdo,$f);
        check((int)scalar($pdo,"SELECT COUNT(*) FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.uuid=? AND q.status='pending' AND q.sync_version BETWEEN 1 AND ?",[$f['key_uuid'],$s['version']])===$s['version'],"$label contiguous pending versions");
    }
}
function createDataset(PDO $pdo): array {
    $d=['uuid'=>Uuid::v4(),'code'=>'access_race_'.bin2hex(random_bytes(16))];
    $pdo->beginTransaction();
    try{
        $pdo->prepare("INSERT INTO datasets(uuid,code,name,status) VALUES (?,?,'{\"en\":\"Concurrency fixture\"}','active')")->execute([$d['uuid'],$d['code']]);
        $d['id']=(int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO dataset_versions(uuid,dataset_id,version,storage_prefix,status,published_at) VALUES (?,?,'test',?,'published',UTC_TIMESTAMP())")->execute([Uuid::v4(),$d['id'],$d['code'].'/current/']);
        $d['version']=(int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE datasets SET current_version_id=? WHERE id=?')->execute([$d['version'],$d['id']]);
        $pdo->prepare("INSERT INTO subscription_plan_datasets(subscription_plan_id,dataset_id) SELECT id,? FROM subscription_plans WHERE code='DATA'")->execute([$d['id']]);
        $pdo->commit();return $d;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function cleanupDataset(PDO $pdo,array $d):void{
    $pdo->beginTransaction();
    try{
        if(!preg_match('/^access_race_[a-f0-9]{32}$/D',$d['code']) || scalar($pdo,'SELECT uuid FROM datasets WHERE id=? AND code=? FOR UPDATE',[$d['id'],$d['code']])!==$d['uuid'])throw new RuntimeException('Unsafe dataset cleanup.');
        if((int)scalar($pdo,'SELECT COUNT(*) FROM api_key_datasets WHERE dataset_id=?',[$d['id']])!==0 || (int)scalar($pdo,'SELECT COUNT(*) FROM dataset_versions WHERE dataset_id=?',[$d['id']])!==1)throw new RuntimeException('Unexpected dataset dependencies.');
        $pdo->prepare('UPDATE datasets SET current_version_id=NULL WHERE id=?')->execute([$d['id']]);
        $pdo->prepare('DELETE FROM subscription_plan_datasets WHERE dataset_id=?')->execute([$d['id']]);
        $pdo->prepare('DELETE FROM dataset_versions WHERE id=? AND dataset_id=?')->execute([$d['version'],$d['id']]);
        $pdo->prepare('DELETE FROM datasets WHERE id=? AND uuid=?')->execute([$d['id'],$d['uuid']]);
        foreach(['datasets'=>'id','dataset_versions'=>'dataset_id','subscription_plan_datasets'=>'dataset_id','api_key_datasets'=>'dataset_id'] as $table=>$col)if((int)scalar($pdo,"SELECT COUNT(*) FROM $table WHERE $col=?",[$d['id']])!==0)throw new RuntimeException('Incomplete dataset cleanup.');
        $pdo->commit();check(true,'Dataset cleanup committed');
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
//--------------------------------------------------
// Execute isolated concurrency scenarios
//--------------------------------------------------
$fixtures=[];$datasets=[];$failed=false;
try{
    check(strtoupper((string)$pdo->query('SELECT @@tx_isolation')->fetchColumn())==='READ-COMMITTED','READ COMMITTED isolation');
    $limit=(int)scalar($pdo,"SELECT max_origins_per_key FROM subscription_plans WHERE code='DATA'",[]);
    check($limit>=2 && $limit<=100,'Origin quota within test bounds');
    for($i=0;$i<2;$i++){
        $fixtures[]=createFixture($pdo);$f=$fixtures[$i];echo 'Fixture: '.json_encode($f).PHP_EOL;
        $pdo->beginTransaction();$k=ApiKeyService::create($pdo,$f['user_id'],$f['account_id'],'1','Access concurrency fixture');$fixtures[$i]['key_uuid']=$k['uuid'];unset($k);$pdo->commit();
        $datasets[]=createDataset($pdo);echo 'Dataset: '.json_encode($datasets[$i]).PHP_EOL;
    }
    [$a,$b]=$fixtures;[$d,$e]=array_column($datasets,'code');
    $x='https://x.example.invalid';$y='https://y.example.invalid';
    for($i=0;$i<$limit-1;$i++)mutate($pdo,$a,'addOrigin',"https://slot$i.example.invalid");
    race($pdo,'Last origin slot',$a,$a,'addOrigin',$x,'addOrigin',$y,'QUOTA_EXCEEDED',1,0);
    race($pdo,'Duplicate origin removal',$a,$a,'removeOrigin',$x,'removeOrigin',$x,'SUCCESS',1,0);
    race($pdo,'Duplicate origin addition',$a,$a,'addOrigin',$x,'addOrigin',$x,'SUCCESS',1,0);
    mutate($pdo,$a,'removeOrigin',$x);
    race($pdo,'Duplicate dataset addition',$a,$a,'addDataset',$d,'addDataset',$d,'SUCCESS',1,0);
    race($pdo,'Duplicate dataset removal',$a,$a,'removeDataset',$d,'removeDataset',$d,'SUCCESS',1,0);
    race($pdo,'Mixed origin and dataset',$a,$a,'addOrigin',$x,'addDataset',$d,'SUCCESS',1,1);
    race($pdo,'Dataset add then remove',$a,$a,'addDataset',$e,'removeDataset',$e,'SUCCESS',1,1);
    race($pdo,'Rollback then waiting addition',$a,$a,'removeOrigin',$x,'removeOrigin',$x,'SUCCESS',0,1,true);
    race($pdo,'Independent origins',$a,$b,'addOrigin',$x,'addOrigin',$y,'SUCCESS',1,1,false,true);
    race($pdo,'Independent dataset remove and add',$a,$b,'removeDataset',$d,'addDataset',$d,'SUCCESS',1,1);
    race($pdo,'Revocation then dataset addition',$a,$a,'revoke','','addDataset',$e,'REVOKED',1,0);
}catch(Throwable $e){$failed=true;fwrite(STDERR,'Test failed: '.get_class($e).' '.$e->getMessage().PHP_EOL);}
finally{
    if($pdo->inTransaction())$pdo->rollBack();
    foreach($fixtures as $f){try{cleanupTestUser($pdo,$f);check(true,'Account cleanup committed');}catch(Throwable $e){$failed=true;fwrite(STDERR,'Account cleanup failed; inspect fixture IDs above.'.PHP_EOL);}}
    foreach($datasets as $d){try{cleanupDataset($pdo,$d);}catch(Throwable $e){$failed=true;fwrite(STDERR,'Dataset cleanup failed; inspect fixture IDs above.'.PHP_EOL);}}
}
echo "\nPassed: $passed\nResult: ".($failed?'FAILED':'OK').PHP_EOL;
exit($failed?1:0);
