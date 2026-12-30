<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
putenv('MIGRATION_ENV=local');
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../lib/Uuid.php';
require_once __DIR__.'/../lib/BillingSubscriptionReconciler.php';
require_once __DIR__.'/../lib/ApiKeySyncService.php';

$pdo = database_pdo();
if (getenv('APP_ENV') !== 'local'
    || $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'u310942610_3dtiles_local') {
    throw new RuntimeException('LOCAL database required');
}
function run(PDO $pdo,string $sql,array $args=[]): PDOStatement {
    $s=$pdo->prepare($sql); $s->execute($args); return $s;
}
$passed=0; $total=0;
function check(string $label,bool $ok): void {
    global $passed,$total;
    ++$total; $passed+=(int)$ok;
    echo ($ok?'PASS':'FAIL')." | $label\n";
}
function rejects(callable $fn,string $class): bool {
    try { $fn(); return false; } catch (Throwable $e) { if (!$e instanceof $class) throw $e; return true; }
}
if (!ApiKeySyncService::acquireSyncLock($pdo)) {
    throw new RuntimeException('Stop local API key sync worker before test');
}
$tag='billing_reconcile_'.bin2hex(random_bytes(8));
$uuid=Uuid::v4();
$userId=null; $accountId=null; $keyIds=[];
$fixtureCommitted=false;
try {
    $free=(int)$pdo->query("SELECT id FROM subscription_plans WHERE code='FREE' AND active=1 AND api_access_enabled=0")->fetchColumn();
    $data=(int)$pdo->query("SELECT id FROM subscription_plans WHERE code='DATA' AND active=1 AND api_access_enabled=1 AND price_monthly_cents=795")->fetchColumn();
    if ($free<1 || $data<1) throw new RuntimeException('FREE and DATA launch plans required');
    $pdo->beginTransaction();
    run($pdo,"INSERT INTO users(uuid,email,status,email_verified_at) VALUES (?,?,'active',UTC_TIMESTAMP())",[Uuid::v4(),$tag.'@example.invalid']);
    $userId=(int)$pdo->lastInsertId();
    run($pdo,"INSERT INTO accounts(uuid,name,account_type,status) VALUES (?,?,'personal','active')",[$uuid,$tag]);
    $accountId=(int)$pdo->lastInsertId();
    run($pdo,"INSERT INTO account_members(account_id,user_id,role) VALUES (?,?,'owner')",[$accountId,$userId]);
    run($pdo,"INSERT INTO account_subscriptions(account_id,subscription_plan_id,status) VALUES (?,?,'free')",[$accountId,$free]);
    foreach (['active','inactive','revoked'] as $status) {
        run($pdo,"INSERT INTO api_keys(uuid,account_id,created_by_user_id,name,key_hash,key_prefix,status,sync_version)
          VALUES (?,?,?,?,?,?,?,1)",[Uuid::v4(),$accountId,$userId,$tag.'_'.$status,hash('sha256',random_bytes(32)),'testonly',$status]);
        $keyIds[]=(int)$pdo->lastInsertId();
    }
    $pdo->commit();
    $fixtureCommitted=true;
    echo "Temporary fixture: $tag\n";

    $now=(int)$pdo->query('SELECT UNIX_TIMESTAMP(UTC_TIMESTAMP())')->fetchColumn();
    $start=$now-3600;
    $end=$now+86400;
    $customer='cus_'.$tag;
    $sid='sub_'.$tag;
    $active=['external_user_id'=>$uuid,'subscription_id'=>$sid,'status'=>'active',
        'items'=>[['product'=>'standard','quantity'=>1]],
        'current_period_start'=>$start,'current_period_end'=>$end,'cancel_at_period_end'=>false,'cancel_at'=>null];
    $refresh=static function(array $snapshots, ?string $customerOverride=null) use($pdo,$uuid,$customer): array {
        return BillingSubscriptionReconciler::refresh($pdo,$uuid,static function($id) use($pdo,$uuid,$customer,$customerOverride,$snapshots): array {
            if ($id!==$uuid || $pdo->inTransaction()) throw new LogicException('Invalid fetch boundary');
            return ['stripe_customer_id'=>$customerOverride??$customer,'subscriptions'=>$snapshots];
        });
    };
    $row=fn()=>run($pdo,'SELECT * FROM account_subscriptions WHERE account_id=?',[$accountId])->fetch(PDO::FETCH_ASSOC);
    $keys=fn()=>run($pdo,'SELECT id,status,sync_version FROM api_keys WHERE account_id=? ORDER BY id',[$accountId])->fetchAll(PDO::FETCH_ASSOC);
    $jobs=fn()=> (int)run($pdo,'SELECT COUNT(*) FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.account_id=?',[$accountId])->fetchColumn();
    $effective=fn(int $id)=>ApiKeySyncService::buildEffectiveConfiguration($pdo,$id)['payload'];
    $r=$refresh([$active]);
    check('Activation updates subscription and queues all keys',$r===['changed'=>true,'quarantined'=>false,'queued'=>3]);
    check('Local DATA plan and customer link',(int)$row()['subscription_plan_id']===$data && $row()['stripe_customer_id']===$customer && $row()['stripe_subscription_id']===$sid);
    check('UTC timestamps persisted',$row()['current_period_start']===gmdate('Y-m-d H:i:s',$start) && $row()['current_period_end']===gmdate('Y-m-d H:i:s',$end));
    check('Queue entries created',$jobs()===3);
    check('Key statuses unchanged',array_column($keys(),'status')===['active','inactive','revoked']);
    check('All versions incremented',array_map('intval',array_column($keys(),'sync_version'))===[2,2,2]);
    check('Effective active key expiry',$effective($keyIds[0])['active']===true && $effective($keyIds[0])['expires_at']===gmdate('Y-m-d\TH:i:s\Z',$end));
    check('Inactive and revoked remain denied',$effective($keyIds[1])['active']===false && $effective($keyIds[2])['active']===false);
    check('Duplicate snapshot is no-op',$refresh([$active])===['changed'=>false,'quarantined'=>false,'queued'=>0] && $jobs()===3);
    $renew=array_replace($active,['current_period_end'=>$end+86400]);
    check('Renewal queues a new version',$refresh([$renew])['queued']===3 && $jobs()===6);
    check('Renewal extends effective expiry',$effective($keyIds[0])['expires_at']===gmdate('Y-m-d\TH:i:s\Z',$end+86400));
    $scheduled=array_replace($renew,['cancel_at_period_end'=>true,'cancel_at'=>$end]);
    check('Scheduled cancellation retains active access',$refresh([$scheduled])['queued']===3 && $effective($keyIds[0])['active']===true);
    check('Earlier scheduled date caps key expiry',$effective($keyIds[0])['expires_at']===gmdate('Y-m-d\TH:i:s\Z',$end));
    $pastDue=array_replace($renew,['status'=>'past_due']);
    check('Past due retains access',$refresh([$pastDue])['queued']===3 && $effective($keyIds[0])['active']===true);
    $unpaid=array_replace($renew,['status'=>'unpaid']);
    check('Unpaid revokes access',$refresh([$unpaid])['queued']===3 && $effective($keyIds[0])['active']===false);
    check('Payment recovery restores only eligible key',$refresh([$renew])['queued']===3 && $effective($keyIds[0])['active']===true && $effective($keyIds[2])['active']===false);
    $before=[$row(),$keys(),$jobs()];
    check('Network failure propagated',rejects(fn()=>BillingSubscriptionReconciler::refresh($pdo,$uuid,static function(){throw new RuntimeException('Simulated network failure');}),RuntimeException::class));
    check('Network failure leaves confirmed state unchanged',$before===[$row(),$keys(),$jobs()]);
    check('Foreign customer rejected',rejects(fn()=>$refresh([$renew],'cus_foreign_'.$tag),DomainException::class));
    check('Foreign account rejected',rejects(fn()=>$refresh([array_replace($renew,['external_user_id'=>Uuid::v4()])]),DomainException::class));
    check('Foreign identity leaves state unchanged',$before===[$row(),$keys(),$jobs()]);
    $invalid=array_replace($renew,['items'=>[]]);
    $r=$refresh([$invalid]);
    check('Known invalid product quarantines without changing identity',$r===['changed'=>true,'quarantined'=>true,'queued'=>3] && $row()['stripe_customer_id']===$customer);
    check('Quarantine denies effective access',$row()['current_period_end']===null && $effective($keyIds[0])['active']===false);
    check('Repeated quarantine is no-op',$refresh([$invalid])===['changed'=>false,'quarantined'=>true,'queued'=>0]);
    check('Valid snapshot restores access after quarantine',$refresh([$renew])['queued']===3 && $effective($keyIds[0])['active']===true);
    $badDate=array_replace($renew,['current_period_end'=>null]);
    check('Missing period persisted as unusable',$refresh([$badDate])['queued']===3 && $effective($keyIds[0])['active']===false);
    $refresh([$renew]);
    // Force an outbox uniqueness conflict for this fixture only.
    $last=end($keyIds);
    $future=(int)run($pdo,'SELECT sync_version FROM api_keys WHERE id=?',[$last])->fetchColumn()+1;
    run($pdo,"INSERT INTO api_key_sync_queue(api_key_id,sync_version,status) VALUES (?,?,'pending')",[$last,$future]);
    $before=[$row(),$keys(),$jobs()];
    check('Outbox failure propagated',rejects(fn()=>$refresh([$pastDue]),PDOException::class));
    check('Outbox failure rolls back subscription and all key changes',$before===[$row(),$keys(),$jobs()] && !$pdo->inTransaction());
    run($pdo,'DELETE FROM api_key_sync_queue WHERE api_key_id=? AND sync_version=?',[$last,$future]);
    $canceled=array_replace($renew,['status'=>'canceled']);
    check('Terminal cancellation restores FREE',$refresh([$canceled])['queued']===3 && (int)$row()['subscription_plan_id']===$free && $row()['status']==='cancelled');
    check('Cancelled key access denied',$effective($keyIds[0])['active']===false);
    $new=array_replace($renew,['subscription_id'=>$sid.'_new']);
    check('New subscription after cancellation',$refresh([$canceled,$new])['queued']===3 && $row()['stripe_subscription_id']===$sid.'_new' && $effective($keyIds[0])['active']===true);
    check('API key statuses still unchanged',array_column($keys(),'status')===['active','inactive','revoked']);
    check('Audit entries recorded',(int)run($pdo,"SELECT COUNT(*) FROM audit_log WHERE entity_uuid=? AND event_type LIKE 'billing.subscription.%'",[$uuid])->fetchColumn()>0);
    check('No transaction left open',!$pdo->inTransaction());
} finally {
    try {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($fixtureCommitted) {
            $pdo->beginTransaction();
            foreach ($keyIds as $keyId) {
                run($pdo,'DELETE FROM api_key_sync_queue WHERE api_key_id=?',[$keyId]);
                run($pdo,'DELETE FROM api_keys WHERE id=? AND account_id=?',[$keyId,$accountId]);
            }
            run($pdo,'DELETE FROM audit_log WHERE entity_uuid=? AND entity_type=\'account\'',[$uuid]);
            run($pdo,'DELETE FROM account_subscriptions WHERE account_id=?',[$accountId]);
            run($pdo,'DELETE FROM account_members WHERE account_id=? AND user_id=?',[$accountId,$userId]);
            run($pdo,'DELETE FROM accounts WHERE id=? AND uuid=?',[$accountId,$uuid]);
            run($pdo,'DELETE FROM users WHERE id=? AND email=?',[$userId,$tag.'@example.invalid']);
            $pdo->commit();
        }
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        ApiKeySyncService::releaseSyncLock($pdo);
    }
}
echo "$passed/$total TESTS PASSED\n";
exit($passed===$total ? 0 : 1);
