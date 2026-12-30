<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../lib/BillingAccountView.php';
$passed=0;
function check(string $name,bool $ok): void {
    global $passed;
    if (!$ok) { fwrite(STDERR,"FAIL | $name\n"); exit(1); }
    echo "PASS | $name\n"; $passed++;
}
$free=['plan_code'=>'FREE','subscription_status'=>'free','account_status'=>'active','plan_active'=>true,
    'api_access_enabled'=>false,'period_valid'=>false,'current_period_start'=>null,'current_period_end'=>null,
    'cancel_at_period_end'=>false,'max_api_keys'=>0,'max_origins_per_key'=>0];
$view=fn($s,$customer=false,$configured=true,$data=true)=>BillingAccountView::build($s,$customer,$configured,$data,795,'EUR');
$r=$view($free);
check('FREE can start checkout but no DATA access',$r['can_checkout']&&!$r['api_access']&&!$r['can_portal']);
check('Disabled billing cannot start or portal',!$view($free,true,false)['can_checkout']&&!$view($free,true,false)['can_portal']);
check('Missing DATA plan blocks checkout',!$view($free,false,true,false)['can_checkout']);
check('Known customer can access portal',$view($free,true)['can_portal']);
$active=array_replace($free,['plan_code'=>'DATA','subscription_status'=>'active','api_access_enabled'=>true,'period_valid'=>true,'current_period_start'=>'2026-12-24 10:00:00','current_period_end'=>'2027-01-24 10:00:00','max_api_keys'=>5,'max_origins_per_key'=>10]);
$r=$view($active,true);
check('Valid DATA has access and quotas',$r['api_access']&&$r['max_api_keys']===5&&$r['max_origins_per_key']===10&&!$r['can_checkout']);
check('Scheduled cancellation retains active access',$view(array_replace($active,['cancel_at_period_end'=>true]),true)['api_access']);
check('Expired period denies access',!$view(array_replace($active,['period_valid'=>false]),true)['api_access']);
check('Past due retains access',$view(array_replace($active,['subscription_status'=>'past_due']),true)['api_access']);
check('Expired past due period denies access',!$view(array_replace($active,['subscription_status'=>'past_due','period_valid'=>false]),true)['api_access']);
check('Unpaid denies access',!$view(array_replace($active,['subscription_status'=>'unpaid']),true)['api_access']);
check('Inactive account denies access',!$view(array_replace($active,['account_status'=>'suspended']),true)['api_access']);
check('Cancelled FREE can re-subscribe',$view(array_replace($free,['subscription_status'=>'cancelled']),true)['can_checkout']);
check('No Stripe identifiers in dashboard',!array_key_exists('stripe_customer_id',$r)&&!array_key_exists('stripe_subscription_id',$r));
echo "$passed/$passed TESTS PASSED\n";
