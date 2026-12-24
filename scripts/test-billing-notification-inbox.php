<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
putenv('MIGRATION_ENV=local');
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../lib/BillingNotificationInbox.php';
require_once __DIR__.'/../lib/Uuid.php';

$pdo=database_pdo();
if (getenv('APP_ENV')!=='local' || $pdo->query('SELECT DATABASE()')->fetchColumn()!=='u310942610_3dtiles_local') throw new RuntimeException('LOCAL database required');
$secret=bin2hex(random_bytes(32));
$now=time();
$ts=(string)$now;
$event='evt_inbox_test_'.bin2hex(random_bytes(12));
$account=Uuid::v4();
$data=['event_id'=>$event,'external_user_id'=>$account,'subscription_id'=>'sub_inbox_test','status'=>'active'];
$raw=json_encode($data,JSON_THROW_ON_ERROR);
$sign=fn(string $body,string $stamp)=>hash_hmac('sha256',$stamp.'.'.$body,$secret);
$sig=$sign($raw,$ts);
$verify=fn(string $body,string $stamp,string $signature)=>BillingNotificationInbox::verify($body,$stamp,$signature,$secret,$now);
$accept=fn(string $body,string $stamp,string $signature)=>BillingNotificationInbox::accept($pdo,$body,$stamp,$signature,$secret,$now);
$passed=0;$total=0;
function check(string $label,bool $ok): void {
    global $passed,$total;
    ++$total;$passed+=(int)$ok;
    echo ($ok?'PASS':'FAIL')." | $label\n";
}
function rejects(callable $fn,int $code): bool {
    try {$fn(); return false;} catch (RuntimeException $e) {return $e->getCode()===$code;}
}
function query(PDO $pdo,string $sql,array $args): PDOStatement {
    $s=$pdo->prepare($sql);$s->execute($args);return $s;
}
$expected=['event_id'=>$event,'account_uuid'=>$account,'subscription_id'=>'sub_inbox_test','payload_hash'=>hash('sha256',$raw)];
check('Valid signed notification',$verify($raw,$ts,$sig)===$expected);
check('Tampered body rejected',rejects(fn()=>$verify($raw.' ',$ts,$sig),401));
check('Wrong signature rejected',rejects(fn()=>$verify($raw,$ts,str_repeat('0',64)),401));
check('Missing signature rejected',rejects(fn()=>$verify($raw,$ts,''),401));
check('Wrong signing secret rejected',rejects(fn()=>BillingNotificationInbox::verify($raw,$ts,$sig,bin2hex(random_bytes(32)),$now),401));
check('Missing secret disables verification',rejects(fn()=>BillingNotificationInbox::verify($raw,$ts,$sig,'',$now),503));
$old=(string)($now-301);$future=(string)($now+301);$edge=(string)($now-300);
check('Stale timestamp rejected',rejects(fn()=>$verify($raw,$old,$sign($raw,$old)),401));
check('Far future timestamp rejected',rejects(fn()=>$verify($raw,$future,$sign($raw,$future)),401));
check('Timestamp tolerance boundary',$verify($raw,$edge,$sign($raw,$edge))===$expected);
check('Malformed timestamp rejected',rejects(fn()=>$verify($raw,'invalid',$sign($raw,'invalid')),401));
check('Oversized body rejected',rejects(fn()=>$verify(str_repeat('x',BillingNotificationInbox::MAX_BODY_BYTES+1),$ts,$sig),413));
foreach (['Invalid JSON'=>'not JSON','JSON list'=>'[]','Missing ID'=>json_encode(['external_user_id'=>$account]),
    'Email account'=>json_encode(array_replace($data,['external_user_id'=>'test@example.invalid'])),
    'Invalid event'=>json_encode(array_replace($data,['event_id'=>'bad'])),
    'Invalid subscription'=>json_encode(array_replace($data,['subscription_id'=>'bad']))] as $label=>$body) {
    check($label.' rejected',rejects(fn()=>$verify($body,$ts,$sign($body,$ts)),400));
}
$created=false;
try {
    $before=query($pdo,'SELECT COUNT(*) FROM billing_notifications WHERE event_id=?',[$event])->fetchColumn();
    if ((int)$before!==0) throw new RuntimeException('Fixture ID already exists');
    check('Invalid signature never enters inbox',rejects(fn()=>$accept($raw,$ts,str_repeat('0',64)),401)
        && (int)query($pdo,'SELECT COUNT(*) FROM billing_notifications WHERE event_id=?',[$event])->fetchColumn()===0);
    $created=$accept($raw,$ts,$sig);
    check('Signed callback durably accepted',$created);
    $row=fn()=>query($pdo,'SELECT * FROM billing_notifications WHERE event_id=?',[$event])->fetch(PDO::FETCH_ASSOC);
    $first=$row();
    check('Correct identity and digest persisted',$first['account_uuid']===$account && $first['subscription_id']==='sub_inbox_test' && $first['payload_hash']===$expected['payload_hash']);
    check('New event pending, no processing attempted',$first['status']==='pending' && (int)$first['attempts']===0);
    $later=(string)($now+1);
    check('Retry timestamp does not change event identity',$accept($raw,$later,$sign($raw,$later))===false && $row()===$first);
    $changed=json_encode(array_replace($data,['status'=>'past_due']),JSON_THROW_ON_ERROR);
    check('Conflicting same event ID rejected',rejects(fn()=>$accept($changed,$ts,$sign($changed,$ts)),409) && $row()===$first);
    query($pdo,"UPDATE billing_notifications SET status='processed',processed_at=UTC_TIMESTAMP() WHERE event_id=?",[$event]);
    $processed=$row();
    check('Duplicate processed event does not requeue',$accept($raw,$ts,$sig)===false && $row()===$processed);
    check('Exactly one inbox entry',(int)query($pdo,'SELECT COUNT(*) FROM billing_notifications WHERE event_id=?',[$event])->fetchColumn()===1);
    check('No SQL transaction remains',!$pdo->inTransaction());
} finally {
    if ($created) query($pdo,'DELETE FROM billing_notifications WHERE event_id=? AND account_uuid=?',[$event,$account]);
}
echo "$passed/$total TESTS PASSED\n";
exit($passed===$total?0:1);
