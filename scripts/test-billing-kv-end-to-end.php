<?php
declare(strict_types=1);

// Explicit opt-in for real Cloudflare TEST KV writes.
if (PHP_SAPI!=='cli' || ($argv[1]??'')!=='--allow-test-kv' || getenv('MIGRATION_ENV')!=='local') {
    fwrite(STDERR,"Usage: MIGRATION_ENV=local php scripts/test-billing-kv-end-to-end.php --allow-test-kv\n");
    exit(1);
}
ini_set('zend.exception_ignore_args','1');
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../lib/Uuid.php';
require_once __DIR__.'/../lib/BillingNotificationInbox.php';
require_once __DIR__.'/../lib/BillingNotificationWorker.php';
require_once __DIR__.'/../lib/ApiKeySyncService.php';

$pdo=database_pdo();
if (getenv('APP_ENV')!=='local' || $pdo->query('SELECT DATABASE()')->fetchColumn()!=='u310942610_3dtiles_local'
    || getenv('CLOUDFLARE_KV_NAMESPACE_ID')!=='fe8156715abd4e98adab85ab9eca8b20') {
    throw new RuntimeException('LOCAL database and designated TEST KV required');
}
$kv=new CloudflareKvService(); // Also verifies exact TEST account and namespace.
function query(PDO $pdo,string $sql,array $args=[]): PDOStatement {
    $s=$pdo->prepare($sql);$s->execute($args);return $s;
}
$passed=0;$failed=0;
function check(string $label,bool $ok): void {
    global $passed;
    if (!$ok) throw new RuntimeException('Assertion failed: '.$label);
    ++$passed;echo "PASS | $label\n";
}
function awaitKv(CloudflareKvService $kv,string $hash,?array $expected): bool {
    $deadline=hrtime(true)+180_000_000_000;
    do {
        if ($kv->get($hash)===$expected) return true;
        if (hrtime(true)>=$deadline) return false;
        sleep(5);
    } while (true);
}
function iso(int $seconds): string {return gmdate('Y-m-d\TH:i:s\Z',$seconds);}

$tag='billing_kv_e2e_'.bin2hex(random_bytes(10));
$uuid=Uuid::v4();
$keyUuid=Uuid::v4();
$hash=hash('sha256',random_bytes(32)); // no usable plaintext API key is retained
$origin='http://localhost:5173';
$accountId=$userId=$keyId=$datasetId=$planId=0;
$owned=$committed=$locked=$writeAttempted=false;
$temporary=[];
try {
    check('Exclusive local key sync lock',ApiKeySyncService::acquireSyncLock($pdo));
    $locked=true;
    // Shadow the two queues on this connection only. Never claim real jobs.
    foreach (['api_key_sync_queue','billing_notifications'] as $table) {
        $template='billing_e2e_template';
        $pdo->exec("CREATE TEMPORARY TABLE $template LIKE $table");
        try {
            $pdo->exec("CREATE TEMPORARY TABLE $table LIKE $template");
            $temporary[]=$table;
        } finally {
            $pdo->exec("DROP TEMPORARY TABLE $template");
        }
        check("Isolated $table empty",(int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn()===0);
    }
    check('Temporary TEST KV key absent',$kv->get($hash)===null);
    $owned=true;
    echo "Temporary fixture: $tag\nTemporary TEST KV hash: $hash\n";

    $free=(int)$pdo->query("SELECT id FROM subscription_plans WHERE code='FREE' AND active=1 AND api_access_enabled=0")->fetchColumn();
    $planId=(int)$pdo->query("SELECT id FROM subscription_plans WHERE code='DATA' AND active=1 AND api_access_enabled=1 AND price_monthly_cents=795")->fetchColumn();
    if ($free<1 || $planId<1) throw new RuntimeException('Launch plans required');
    $pdo->beginTransaction();
    query($pdo,"INSERT INTO users(uuid,email,status,email_verified_at) VALUES (?,?,'active',UTC_TIMESTAMP())",[Uuid::v4(),$tag.'@example.invalid']);
    $userId=(int)$pdo->lastInsertId();
    query($pdo,"INSERT INTO accounts(uuid,name,account_type,status) VALUES (?,?,'personal','active')",[$uuid,$tag]);
    $accountId=(int)$pdo->lastInsertId();
    query($pdo,"INSERT INTO account_members(account_id,user_id,role) VALUES (?,?,'owner')",[$accountId,$userId]);
    query($pdo,"INSERT INTO account_subscriptions(account_id,subscription_plan_id,status) VALUES (?,?,'free')",[$accountId,$free]);
    query($pdo,"INSERT INTO api_keys(uuid,account_id,created_by_user_id,name,key_hash,key_prefix,status,sync_version)
        VALUES (?,?,?,?,?,?,'active',1)",[$keyUuid,$accountId,$userId,$tag,$hash,substr($hash,0,8)]);
    $keyId=(int)$pdo->lastInsertId();
    query($pdo,'INSERT INTO api_key_origins(api_key_id,origin) VALUES (?,?)',[$keyId,$origin]);
    // Synthetic dataset: no R2 content and no actual tileset access.
    // Temporary entitlement is LOCAL only; existing assignments are untouched.
    query($pdo,"INSERT INTO datasets(uuid,code,name,status) VALUES (?,?,?,'active')",[Uuid::v4(),$tag,'{"en":"Temporary billing KV test"}']);
    $datasetId=(int)$pdo->lastInsertId();
    query($pdo,"INSERT INTO dataset_versions(uuid,dataset_id,version,storage_prefix,status) VALUES (?,?,?,?,'published')",[Uuid::v4(),$datasetId,'1',$tag.'/no-content']);
    query($pdo,'UPDATE datasets SET current_version_id=? WHERE id=?',[(int)$pdo->lastInsertId(),$datasetId]);
    query($pdo,'INSERT INTO subscription_plan_datasets(subscription_plan_id,dataset_id) VALUES (?,?)',[$planId,$datasetId]);
    query($pdo,'INSERT INTO api_key_datasets(api_key_id,dataset_id) VALUES (?,?)',[$keyId,$datasetId]);
    $pdo->commit();$committed=true;

    $now=(int)$pdo->query('SELECT UNIX_TIMESTAMP(UTC_TIMESTAMP())')->fetchColumn();
    $start=$now-3600;
    $end=$now+86400;
    $renewEnd=$now+172800;
    $cancelAt=$now+43200;
    $secret=bin2hex(random_bytes(32));
    $active=['external_user_id'=>$uuid,'subscription_id'=>'sub_'.$tag,'status'=>'active',
        'items'=>[['product'=>'standard','quantity'=>1]],'current_period_start'=>$start,
        'current_period_end'=>$end,'cancel_at_period_end'=>false,'cancel_at'=>null];
    $response=['stripe_customer_id'=>'cus_'.$tag,'subscriptions'=>[$active]];
    $fetch=static function(string $requested) use($uuid,$pdo,&$response): array {
        if ($requested!==$uuid || $pdo->inTransaction()) throw new LogicException('Invalid fetch boundary');
        return $response;
    };

    $workerId='billing-e2e-'.$tag;
    $phase=static function(string $label,int $version,array $expected) use($pdo,$kv,$hash,$uuid,$tag,$secret,$keyId,$workerId,$fetch,&$writeAttempted): void {
        // Fully signed, but deliberately stale callback fields. They must not
        // determine the current state; the fake central response supplies that.
        $event='evt_'.$tag.'_'.$version;
        $body=json_encode(['event_id'=>$event,'external_user_id'=>$uuid,'subscription_id'=>'sub_old_'.$tag,'status'=>'canceled'],JSON_THROW_ON_ERROR);
        $t=(string)time();
        check("$label signed notice accepted",BillingNotificationInbox::accept($pdo,$body,$t,hash_hmac('sha256',$t.'.'.$body,$secret),$secret,(int)$t));
        $result=BillingNotificationWorker::runForAccount($pdo,$fetch,$uuid);
        check("$label billing worker processed",$result===['busy'=>false,'processed'=>1,'retry'=>0,'failed'=>0]
            && query($pdo,'SELECT status FROM billing_notifications WHERE event_id=?',[$event])->fetchColumn()==='processed');
        $job=ApiKeySyncService::claimNextJob($pdo,$workerId);
        check("$label isolated key sync claim",$job!==null && $job['api_key_id']===$keyId && $job['sync_version']===$version);
        check("$label effective payload matches",ApiKeySyncService::buildEffectiveConfiguration($pdo,$keyId)['payload']===$expected);
        // Keep writes to the same KV key separated; do not retry writes for propagation.
        sleep(2);
        $writeAttempted=true;
        $out=ApiKeySyncService::executeClaimedJob($pdo,$kv,$job['id'],$workerId);
        check("$label key sync completed",$out===['job_id'=>$job['id'],'status'=>'synchronized','sync_version'=>$version,'active'=>$expected['active']]);
        check("$label actual TEST KV payload matches",awaitKv($kv,$hash,$expected));
        check("$label synchronized version and completed job",
            (int)query($pdo,'SELECT synced_version FROM api_keys WHERE id=?',[$keyId])->fetchColumn()===$version
            && query($pdo,'SELECT status FROM api_key_sync_queue WHERE id=?',[$job['id']])->fetchColumn()==='completed');
    };
    $expected=['account_id'=>$accountId,'api_key_id'=>$keyUuid,'sync_version'=>2,'active'=>true,
        'allowed_origins'=>[$origin],'allowed_datasets'=>[$tag],'expires_at'=>iso($end)];
    $phase('Activation',2,$expected);
    $response['subscriptions']=[array_replace($active,['current_period_end'=>$renewEnd])];
    $expected['sync_version']=3;$expected['expires_at']=iso($renewEnd);
    $phase('Renewal',3,$expected);
    $response['subscriptions']=[array_replace($active,['current_period_end'=>$renewEnd,'cancel_at_period_end'=>true,'cancel_at'=>$cancelAt])];
    $expected['sync_version']=4;$expected['expires_at']=iso($cancelAt);
    $phase('Scheduled cancellation',4,$expected);
    $response['subscriptions']=[array_replace($active,['status'=>'canceled'])];
    $expected['sync_version']=5;$expected['active']=false;$expected['allowed_origins']=[];$expected['allowed_datasets']=[];
    $expected['expires_at']='2000-01-01T00:00:00Z';
    $phase('Final cancellation',5,$expected);
    check('Final subscription FREE and cancelled',
        query($pdo,'SELECT status FROM account_subscriptions WHERE account_id=?',[$accountId])->fetchColumn()==='cancelled'
        && (int)query($pdo,'SELECT subscription_plan_id FROM account_subscriptions WHERE account_id=?',[$accountId])->fetchColumn()===$free);
    check('Key status unchanged',query($pdo,'SELECT status FROM api_keys WHERE id=?',[$keyId])->fetchColumn()==='active');
    check('Only four completed sync jobs',(int)$pdo->query("SELECT COUNT(*) FROM api_key_sync_queue WHERE status='completed'")->fetchColumn()===4
        && ApiKeySyncService::claimNextJob($pdo,$workerId)===null);
} catch (Throwable $e) {
    ++$failed;
    // No HTTP body, token, or SQL parameters printed.
    echo '[ERROR] '.get_class($e).' code='.$e->getCode().' line='.$e->getLine().PHP_EOL;
    if ($e instanceof RuntimeException && str_starts_with($e->getMessage(),'Assertion failed: ')) echo $e->getMessage().PHP_EOL;
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($owned) {
        try {
            // Delete only the newly generated hash that was verified absent.
            if ($writeAttempted) {sleep(2);$kv->delete($hash);}
            check('Temporary TEST KV key absent after cleanup',awaitKv($kv,$hash,null));
        } catch (Throwable $e) {
            ++$failed;echo "KV cleanup failed; inspect TEST hash $hash\n";
        }
    }
    if ($committed) {
        try {
            $pdo->beginTransaction();
            if ((int)query($pdo,'SELECT COUNT(*) FROM accounts WHERE id=? AND uuid=? AND name=?',[$accountId,$uuid,$tag])->fetchColumn()!==1
                || (int)query($pdo,'SELECT COUNT(*) FROM api_keys WHERE id=? AND account_id=? AND key_hash=?',[$keyId,$accountId,$hash])->fetchColumn()!==1
                || (int)query($pdo,'SELECT COUNT(*) FROM datasets WHERE id=? AND code=?',[$datasetId,$tag])->fetchColumn()!==1
                || (int)query($pdo,'SELECT COUNT(*) FROM users WHERE id=? AND email=?',[$userId,$tag.'@example.invalid'])->fetchColumn()!==1) {
                throw new RuntimeException('Fixture identity mismatch');
            }
            query($pdo,'DELETE FROM billing_notifications WHERE account_uuid=?',[$uuid]);
            query($pdo,'DELETE FROM api_key_sync_queue WHERE api_key_id=?',[$keyId]);
            query($pdo,'DELETE FROM api_keys WHERE id=? AND account_id=?',[$keyId,$accountId]);
            query($pdo,'DELETE FROM subscription_plan_datasets WHERE subscription_plan_id=? AND dataset_id=?',[$planId,$datasetId]);
            query($pdo,'UPDATE datasets SET current_version_id=NULL WHERE id=?',[$datasetId]);
            query($pdo,'DELETE FROM dataset_versions WHERE dataset_id=?',[$datasetId]);
            query($pdo,'DELETE FROM datasets WHERE id=? AND code=?',[$datasetId,$tag]);
            query($pdo,"DELETE FROM audit_log WHERE entity_uuid=? AND entity_type='account'",[$uuid]);
            query($pdo,'DELETE FROM account_subscriptions WHERE account_id=?',[$accountId]);
            query($pdo,'DELETE FROM account_members WHERE account_id=? AND user_id=?',[$accountId,$userId]);
            query($pdo,'DELETE FROM accounts WHERE id=? AND uuid=?',[$accountId,$uuid]);
            query($pdo,'DELETE FROM users WHERE id=? AND email=?',[$userId,$tag.'@example.invalid']);
            foreach (['accounts'=>[$accountId,'id'],'api_keys'=>[$keyId,'id'],'datasets'=>[$datasetId,'id'],'users'=>[$userId,'id'],'subscription_plan_datasets'=>[$datasetId,'dataset_id']] as $table=>[$id,$column]) {
                if ((int)query($pdo,"SELECT COUNT(*) FROM $table WHERE $column=?",[$id])->fetchColumn()!==0) throw new RuntimeException('Incomplete fixture cleanup');
            }
            $pdo->commit();
            check('Temporary LOCAL fixture cleaned up',true);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ++$failed;echo "LOCAL cleanup failed; inspect fixture $tag\n";
        }
    }
    foreach (array_reverse($temporary) as $table) {
        try {$pdo->exec("DROP TEMPORARY TABLE $table");check("Isolated $table removed",true);}
        catch (Throwable $e) {++$failed;echo "Temporary table cleanup failed: $table\n";}
    }
    if ($locked) {
        try {ApiKeySyncService::releaseSyncLock($pdo);check('Exclusive lock released',true);}
        catch (Throwable $e) {++$failed;echo "Sync lock cleanup failed\n";}
    }
}
echo "Passed: $passed\nFailed: $failed\nResult: ".($failed===0?'OK':'FAILED').PHP_EOL;
exit($failed===0?0:1);
