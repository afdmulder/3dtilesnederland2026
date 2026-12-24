<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/../lib/BillingSubscriptionProjection.php';

$account = '12345678-1234-4234-8234-123456789abc';
$start = 1798099257;
$end = 1800777657;
$active = [
    'external_user_id'=>$account,
    'subscription_id'=>'sub_current',
    'status'=>'active',
    'items'=>[['product'=>'standard','quantity'=>1]],
    'current_period_start'=>$start,
    'current_period_end'=>$end,
    'cancel_at_period_end'=>false,
    'cancel_at'=>null
];
$old = array_replace($active, ['subscription_id'=>'sub_old','status'=>'canceled']);
$project = fn(array $snapshots, ?string $customer=null, ?string $subscription=null) =>
    BillingSubscriptionProjection::project($account,
        ['stripe_customer_id'=>'cus_example','subscriptions'=>$snapshots],
        $customer, $subscription);
$passed=0; $total=0;
function check(string $label, bool $ok): void {
    global $passed,$total;
    ++$total; $passed += (int)$ok;
    echo ($ok?'PASS':'FAIL')." | $label\n";
}
function rejected(callable $fn): bool {
    try { $fn(); return false; } catch (DomainException $e) { return true; }
}
$expected = [
    'plan_code'=>'DATA','stripe_customer_id'=>'cus_example','stripe_subscription_id'=>'sub_current',
    'status'=>'active','current_period_start'=>'2026-12-24 08:00:57',
    'current_period_end'=>'2027-01-24 08:00:57','cancel_at_period_end'=>false
];
check('Active STANDARD maps to DATA in UTC', $project([$active])===$expected);
check('Terminal history ignored when current exists', $project([$old,$active])===$expected);
check('Renewal after historical cancellation', $project([$old,$active], 'cus_example','sub_old')===$expected);
check('Empty history means FREE', $project([])['plan_code']==='FREE' && $project([])['status']==='free');
check('Terminal only means FREE cancelled', $project([$old])['plan_code']==='FREE' && $project([$old])['status']==='cancelled');
check('Preserve known terminal link', $project([$old], 'cus_example','sub_old')['stripe_subscription_id']==='sub_old');
check('Incomplete expired is terminal', $project([array_replace($old,['status'=>'incomplete_expired'])])['status']==='cancelled');
check('Scheduled end preserves DATA period', $project([array_replace($active,['cancel_at_period_end'=>true])])===array_replace($expected,['cancel_at_period_end'=>true]));
check('Earlier cancel_at caps effective end', $project([array_replace($active,['cancel_at'=>$start+60])])===array_replace($expected,['current_period_end'=>'2026-12-24 08:01:57','cancel_at_period_end'=>true]));
check('Later cancel_at cannot extend period', $project([array_replace($active,['cancel_at'=>$end+60])])===array_replace($expected,['cancel_at_period_end'=>true]));
check('Cancellation at period start denies usable period', $project([array_replace($active,['cancel_at'=>$start])])['current_period_end']===null);
check('Cancellation before period start denies usable period', $project([array_replace($active,['cancel_at'=>$start-1])])['current_period_start']===null);
foreach (['trialing','incomplete','past_due','unpaid','paused'] as $status) {
    check('Preserve status '.$status, $project([array_replace($active,['status'=>$status])])['status']===$status);
}
foreach ([
    'Missing end'=>['current_period_end'=>null],
    'String timestamp'=>['current_period_end'=>(string)$end],
    'Reversed period'=>['current_period_end'=>$start-1],
    'Equal dates'=>['current_period_end'=>$start],
    'Zero start'=>['current_period_start'=>0],
    'Out of range'=>['current_period_end'=>253402300800],
    'Invalid cancellation'=>['cancel_at'=>'tomorrow'],
    'Invalid cancellation flag'=>['cancel_at_period_end'=>1]
] as $name=>$changes) {
    $p=$project([array_replace($active,$changes)]);
    check($name.' denies usable period', $p['current_period_start']===null && $p['current_period_end']===null);
}
$missing=$active; unset($missing['cancel_at']);
check('Missing cancellation field denies usable period', $project([$missing])['current_period_end']===null);
check('Foreign customer rejected', rejected(fn()=>$project([$active],'cus_other')));
check('Foreign account rejected', rejected(fn()=>$project([array_replace($active,['external_user_id'=>'other'])])));
check('Duplicate ID rejected', rejected(fn()=>$project([$active,$active])));
check('Multiple current subscriptions rejected', rejected(fn()=>$project([$active,array_replace($old,['status'=>'past_due'])])));
check('Missing known subscription rejected', rejected(fn()=>$project([$active],'cus_example','sub_missing')));
check('Unknown status rejected', rejected(fn()=>$project([array_replace($active,['status'=>'other'])])));
check('Foreign product rejected', rejected(fn()=>$project([array_replace($active,['items'=>[['product'=>'plus','quantity'=>1]]])])));
check('Empty items rejected', rejected(fn()=>$project([array_replace($active,['items'=>[]])])));
check('Multiple items rejected', rejected(fn()=>$project([array_replace($active,['items'=>[$active['items'][0],$active['items'][0]]])])));
check('Quantity two rejected', rejected(fn()=>$project([array_replace($active,['items'=>[['product'=>'standard','quantity'=>2]]])])));
check('String quantity rejected', rejected(fn()=>$project([array_replace($active,['items'=>[['product'=>'standard','quantity'=>'1']]])])));
echo "$passed/$total TESTS PASSED\n";
exit($passed===$total ? 0 : 1);
