<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
putenv('MIGRATION_ENV=local');
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../lib/Uuid.php';
require_once __DIR__.'/../lib/BillingNotificationInbox.php';
require_once __DIR__.'/../lib/BillingNotificationWorker.php';
require_once __DIR__.'/../lib/ApiKeySyncService.php';

$pdo=database_pdo();
if (getenv('APP_ENV')!=='local' || $pdo->query('SELECT DATABASE()')->fetchColumn()!=='u310942610_3dtiles_local') throw new RuntimeException('LOCAL database required');
function query(PDO $pdo,string $sql,array $args=[]): PDOStatement {
    $s=$pdo->prepare($sql);$s->execute($args);return $s;
}
$passed=0;$total=0;
function check(string $label,bool $ok): void {
    global $passed,$total;
    ++$total;$passed+=(int)$ok;
    echo ($ok?'PASS':'FAIL')." | $label\n";
}
if (!ApiKeySyncService::acquireSyncLock($pdo)) throw new RuntimeException('Stop local API key sync worker first');
$tag='billing_worker_'.bin2hex(random_bytes(8));
$uuid=Uuid::v4();
$userId=null;$accountId=null;$keyId=null;$created=false;
$secret=bin2hex(random_bytes(32));
$customer='cus_'.$tag;
$sid='sub_'.$tag;
$lockName='3dtilesnederland:local:billing-notifications';
try {
    $free=(int)$pdo->query("SELECT id FROM subscription_plans WHERE code='FREE' AND active=1 AND api_access_enabled=0")->fetchColumn();
    $data=(int)$pdo->query("SELECT id FROM subscription_plans WHERE code='DATA' AND active=1 AND api_access_enabled=1 AND price_monthly_cents=795")->fetchColumn();
    if ($free<1 || $data<1) throw new RuntimeException('Launch plans required');
    $pdo->beginTransaction();
    query($pdo,"INSERT INTO users(uuid,email,status,email_verified_at) VALUES (?,?,'active',UTC_TIMESTAMP())",[Uuid::v4(),$tag.'@example.invalid']);
    $userId=(int)$pdo->lastInsertId();
    query($pdo,"INSERT INTO accounts(uuid,name,account_type,status) VALUES (?,?,'personal','active')",[$uuid,$tag]);
    $accountId=(int)$pdo->lastInsertId();
    query($pdo,"INSERT INTO account_members(account_id,user_id,role) VALUES (?,?,'owner')",[$accountId,$userId]);
    query($pdo,"INSERT INTO account_subscriptions(account_id,subscription_plan_id,status) VALUES (?,?,'free')",[$accountId,$free]);
    query($pdo,"INSERT INTO api_keys(uuid,account_id,created_by_user_id,name,key_hash,key_prefix,status,sync_version)
        VALUES (?,?,?,?,?,?,'active',1)",[Uuid::v4(),$accountId,$userId,$tag,hash('sha256',random_bytes(32)),'testonly']);
    $keyId=(int)$pdo->lastInsertId();
    $pdo->commit();$created=true;
    echo "Temporary fixture: $tag\n";

    $now=(int)$pdo->query('SELECT UNIX_TIMESTAMP(UTC_TIMESTAMP())')->fetchColumn();
    $active=['external_user_id'=>$uuid,'subscription_id'=>$sid,'status'=>'active',
        'items'=>[['product'=>'standard','quantity'=>1]],'current_period_start'=>$now-3600,
        'current_period_end'=>$now+86400,'cancel_at_period_end'=>false,'cancel_at'=>null];
    $response=['stripe_customer_id'=>$customer,'subscriptions'=>[$active]];
    $failure=null;$fetchCount=0;
    $fetch=static function(string $account) use($uuid,$pdo,&$response,&$failure,&$fetchCount): array {
        if ($account!==$uuid || $pdo->inTransaction()) throw new LogicException('Incorrect fetch boundary');
        $fetchCount++;
        if ($failure!==null) throw new RuntimeException('Synthetic failure',$failure);
        return $response;
    };
    $run=fn(int $limit=100)=>BillingNotificationWorker::runForAccount($pdo,$fetch,$uuid,$limit);
    $insert=static function(string $label,string $claimedStatus='canceled') use($pdo,$uuid,$tag,$secret,$sid): string {
        $event='evt_'.$tag.'_'.$label;
        $body=json_encode(['event_id'=>$event,'external_user_id'=>$uuid,'subscription_id'=>$sid.'_historical','status'=>$claimedStatus],JSON_THROW_ON_ERROR);
        $t=(string)time();
        if (!BillingNotificationInbox::accept($pdo,$body,$t,hash_hmac('sha256',$t.'.'.$body,$secret),$secret,(int)$t)) {
            throw new RuntimeException('Fixture event duplicate');
        }
        return $event;
    };
    $eventRow=fn(string $event)=>query($pdo,'SELECT * FROM billing_notifications WHERE event_id=?',[$event])->fetch(PDO::FETCH_ASSOC);
    $sub=fn()=>query($pdo,'SELECT * FROM account_subscriptions WHERE account_id=?',[$accountId])->fetch(PDO::FETCH_ASSOC);
    $jobs=fn()=>(int)query($pdo,'SELECT COUNT(*) FROM api_key_sync_queue WHERE api_key_id=?',[$keyId])->fetchColumn();
    $effective=fn()=>ApiKeySyncService::buildEffectiveConfiguration($pdo,$keyId)['payload'];
    $due=fn(string $event)=>query($pdo,'UPDATE billing_notifications SET next_attempt_at=UTC_TIMESTAMP() WHERE event_id=?',[$event]);

    $e1=$insert('first','canceled');
    check('Worker processes signed inbox event',$run()===['busy'=>false,'processed'=>1,'retry'=>0,'failed'=>0]);
    check('Latest response wins over obsolete callback status',(int)$sub()['subscription_plan_id']===$data && $sub()['status']==='active' && $effective()['active']===true);
    check('Subscription and outbox updated before acknowledgement',$jobs()===1 && $eventRow($e1)['status']==='processed' && $eventRow($e1)['processed_at']!==null);
    $before=$fetchCount;
    check('Processed event not fetched twice',$run()['processed']===0 && $fetchCount===$before);
    $e2=$insert('duplicate_snapshot');
    check('Different event with same state is acknowledged without extra key jobs',$run()['processed']===1 && $jobs()===1 && $eventRow($e2)['status']==='processed');
    $response['subscriptions']=[array_replace($active,['current_period_end'=>$now+172800])];
    $e3=$insert('crash_recovery');
    // Simulate process interruption after reconciler committed, before inbox ack.
    BillingSubscriptionReconciler::refresh($pdo,$uuid,$fetch);
    check('Simulated crash leaves pending notice',$eventRow($e3)['status']==='pending' && $jobs()===2);
    check('Replay after simulated crash is idempotent',$run()['processed']===1 && $jobs()===2 && $eventRow($e3)['status']==='processed');
    $e4=$insert('transient');
    $failure=503;
    $snapshot=$sub();
    check('Transient failure schedules retry',$run()['retry']===1 && $eventRow($e4)['status']==='pending' && (int)$eventRow($e4)['attempts']===1);
    check('Retry preserves last confirmed state',$sub()===$snapshot && $jobs()===2);
    check('Retry backoff in future',strtotime($eventRow($e4)['next_attempt_at'].' UTC')>time() && $eventRow($e4)['last_error']!==null);
    $before=$fetchCount;
    check('Future retry not processed',$run()['retry']===0 && $fetchCount===$before);
    $failure=null;$due($e4);
    check('Retry succeeds and clears error',$run()['processed']===1 && $eventRow($e4)['status']==='processed' && $eventRow($e4)['last_error']===null && (int)$eventRow($e4)['attempts']===1);

    $e5=$insert('quarantine');
    $response['subscriptions']=[array_replace($active,['items'=>[]])];
    check('Quarantined snapshot is not acknowledged as healthy',$run()['retry']===1 && $eventRow($e5)['status']==='pending' && $eventRow($e5)['last_error']==='Verified snapshot quarantined');
    check('Quarantine revoked effective rights',$effective()['active']===false);
    $response['subscriptions']=[$active];$due($e5);
    check('Valid subsequent snapshot recovers access',$run()['processed']===1 && $effective()['active']===true);
    $e6=$insert('exhausted');
    query($pdo,'UPDATE billing_notifications SET attempts=11 WHERE event_id=?',[$e6]);
    $failure=401;
    check('Twelfth failed attempt exhausts event',$run()['failed']===1 && $eventRow($e6)['status']==='failed' && (int)$eventRow($e6)['attempts']===12);
    $before=$fetchCount;$failure=null;
    check('Exhausted event not automatically retried',$run()['processed']===0 && $fetchCount===$before);

    $e7=$insert('cancel');
    $response['subscriptions']=[array_replace($active,['status'=>'canceled'])];
    check('Final cancellation processed',$run()['processed']===1 && $sub()['status']==='cancelled' && $effective()['active']===false);
    $e8=$insert('batch_a');$e9=$insert('batch_b');
    check('Batch limit enforced',$run(1)['processed']===1 && $eventRow($e8)['status']==='processed' && $eventRow($e9)['status']==='pending');
    check('Next batch completes remaining event',$run(1)['processed']===1 && $eventRow($e9)['status']==='processed');
    $before=$fetchCount;
    check('Worker empty batch is no-op',$run()===['busy'=>false,'processed'=>0,'retry'=>0,'failed'=>0] && $fetchCount===$before);
    query($pdo,'SELECT GET_LOCK(?,0)',[$lockName])->fetchColumn();
    try {
        $rejected=false;
        try {$run();} catch (LogicException $e) {$rejected=true;}
        check('Recursive worker rejected',$rejected);
    } finally {query($pdo,'SELECT RELEASE_LOCK(?)',[$lockName])->closeCursor();}
    check('No transaction or worker lock left open',!$pdo->inTransaction() && (int)query($pdo,'SELECT IS_FREE_LOCK(?)',[$lockName])->fetchColumn()===1);
} finally {
    try {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($created) {
            $pdo->beginTransaction();
            query($pdo,'DELETE FROM billing_notifications WHERE account_uuid=?',[$uuid]);
            query($pdo,'DELETE FROM api_key_sync_queue WHERE api_key_id=?',[$keyId]);
            query($pdo,'DELETE FROM api_keys WHERE id=? AND account_id=?',[$keyId,$accountId]);
            query($pdo,"DELETE FROM audit_log WHERE entity_uuid=? AND entity_type='account'",[$uuid]);
            query($pdo,'DELETE FROM account_subscriptions WHERE account_id=?',[$accountId]);
            query($pdo,'DELETE FROM account_members WHERE account_id=? AND user_id=?',[$accountId,$userId]);
            query($pdo,'DELETE FROM accounts WHERE id=? AND uuid=?',[$accountId,$uuid]);
            query($pdo,'DELETE FROM users WHERE id=? AND email=?',[$userId,$tag.'@example.invalid']);
            $pdo->commit();
        }
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        ApiKeySyncService::releaseSyncLock($pdo);
    }
}
echo "$passed/$total TESTS PASSED\n";
exit($passed===$total?0:1);
