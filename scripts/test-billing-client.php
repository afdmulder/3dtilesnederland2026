<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/../lib/BillingClient.php';

// Standalone fake transport: no bootstrap, database, network or real secret.
putenv('APP_ENV=local');
putenv('BILLING_ENABLED=true');
putenv('BILLING_API_URL=https://billing.example.invalid/api/v1');
putenv('BILLING_CLIENT_ID=3dtilesnederland-local');
putenv('BILLING_CLIENT_SECRET=unit-test-only');
$uuid = '12345678-1234-4234-8234-123456789abc';
$requestId = 'checkout-test-1234';
$calls = [];
$status = 200;
$result = null;
$transport = static function(string $url, array $headers, ?string $body) use (&$calls, &$status, &$result, $uuid): array {
    $calls[] = [$url,$headers,$body];
    $path = parse_url($url, PHP_URL_PATH);
    $response = $result ?? match ($path) {
        '/api/v1/health','/api/v1/ready' => ['ok'=>true],
        '/api/v1/application' => ['id'=>'3dtilesnederland-local'],
        '/api/v1/products' => ['products'=>[['code'=>'standard']]],
        '/api/v1/checkout' => ['url'=>'https://checkout.stripe.com/c/pay/cs_test_example','session_id'=>'cs_test_example'],
        '/api/v1/portal' => ['url'=>'https://billing.stripe.com/p/session/example'],
        '/api/v1/subscriptions' => ['stripe_customer_id'=>'cus_example','subscriptions'=>[['external_user_id'=>$uuid,'status'=>'active']]],
        default => throw new RuntimeException('Unexpected URL')
    };
    return [$status, is_string($response) ? $response : json_encode($response, JSON_THROW_ON_ERROR)];
};
$passed=0; $total=0;
function check(string $label, bool $ok): void {
    global $passed,$total;
    ++$total; $passed += (int)$ok;
    echo ($ok?'PASS':'FAIL')." | $label\n";
}
function rejects(callable $fn, string $class, int $code): bool {
    try { $fn(); return false; }
    catch (Throwable $e) { return $e instanceof $class && $e->getCode()===$code; }
}
$c = new BillingClient($transport);
$c->verifyConfiguration();
check('Configuration verification', count($calls)===4);
check('Health unauthenticated', $calls[0][1]===['Accept: application/json']);
check('Application credentials', in_array('X-Client-Id: 3dtilesnederland-local',$calls[2][1],true)
    && in_array('X-Client-Secret: unit-test-only',$calls[2][1],true));
$checkout=$c->createCheckout($uuid,$requestId);
check('Checkout response', $checkout['session_id']==='cs_test_example');
check('Fixed product and account payload', json_decode(end($calls)[2],true)===[
    'external_user_id'=>$uuid,'product'=>'standard','request_id'=>$requestId]);
check('Portal response', $c->createPortal($uuid)['url']==='https://billing.stripe.com/p/session/example');
check('Portal account payload', json_decode(end($calls)[2],true)===['external_user_id'=>$uuid]);
check('Subscriptions response', $c->getSubscriptions($uuid)['stripe_customer_id']==='cus_example');
check('Subscriptions query', str_ends_with(end($calls)[0], '?external_user_id='.$uuid) && end($calls)[2]===null);
$before=count($calls);
check('Email not accepted as account', rejects(fn()=>$c->createPortal('test@example.com'),InvalidArgumentException::class,0));
check('Invalid request ID rejected', rejects(fn()=>$c->createCheckout($uuid,'short'),InvalidArgumentException::class,0));
check('Invalid input sends no request', count($calls)===$before);
$result=['url'=>'https://checkout.stripe.com.evil.invalid','session_id'=>'cs_test_example'];
check('Untrusted checkout URL rejected', rejects(fn()=>$c->createCheckout($uuid,$requestId),RuntimeException::class,502));
$result=['url'=>'http://billing.stripe.com/example'];
check('Non-HTTPS portal rejected', rejects(fn()=>$c->createPortal($uuid),RuntimeException::class,502));
$result=['stripe_customer_id'=>'cus_example','subscriptions'=>[['external_user_id'=>'other']]];
check('Foreign account snapshot rejected', rejects(fn()=>$c->getSubscriptions($uuid),RuntimeException::class,502));
$result='not json';
check('Invalid JSON rejected', rejects(fn()=>$c->getSubscriptions($uuid),RuntimeException::class,502));
$result=null;
$status=404;
check('Missing customer propagated', rejects(fn()=>$c->getSubscriptions($uuid),RuntimeException::class,404));
$status=409;
check('Checkout conflict propagated', rejects(fn()=>$c->createCheckout($uuid,$requestId),RuntimeException::class,409));
$status=302;
check('Redirect rejected', rejects(fn()=>$c->createPortal($uuid),RuntimeException::class,502));
$status=200;
putenv('BILLING_ENABLED=false');
check('Disabled configuration rejected', rejects(fn()=>new BillingClient($transport),RuntimeException::class,503));
putenv('BILLING_ENABLED=true');
putenv('BILLING_CLIENT_ID=3dcitytour');
check('Foreign application rejected', rejects(fn()=>new BillingClient($transport),RuntimeException::class,503));
putenv('BILLING_CLIENT_ID=3dtilesnederland-local');
putenv('BILLING_API_URL=http://example.invalid/api/v1');
check('Remote HTTP rejected', rejects(fn()=>new BillingClient($transport),RuntimeException::class,503));
putenv('BILLING_API_URL=http://127.0.0.1:8080/api/v1');
check('Local loopback allowed', new BillingClient($transport) instanceof BillingClient);
putenv('APP_ENV=test');
check('TEST loopback HTTP rejected', rejects(fn()=>new BillingClient($transport),RuntimeException::class,503));
putenv('BILLING_API_URL=https://billing-test.urbanpixels.nl/api/v1');
check('TEST rejects LOCAL client ID', rejects(fn()=>new BillingClient($transport),RuntimeException::class,503));
putenv('BILLING_CLIENT_ID=3dtilesnederland-test');
$testTransport = static function(string $url, array $headers, ?string $body): array {
    $path=parse_url($url, PHP_URL_PATH);
    if ($path !== '/api/v1/health' && !in_array('X-Client-Id: 3dtilesnederland-test',$headers,true)) {
        throw new RuntimeException('Wrong client ID in request');
    }
    return [200,json_encode(match ($path) {
        '/api/v1/health','/api/v1/ready'=>['ok'=>true],
        '/api/v1/application'=>['id'=>'3dtilesnederland-test'],
        '/api/v1/products'=>['products'=>[['code'=>'standard']]],
        default=>throw new RuntimeException('Unexpected URL')
    },JSON_THROW_ON_ERROR)];
};
(new BillingClient($testTransport))->verifyConfiguration();
check('TEST identity and header verified', true);
putenv('BILLING_API_URL=https://example.invalid/api/v1');
check('TEST rejects unexpected billing host', rejects(fn()=>new BillingClient($transport),RuntimeException::class,503));
putenv('APP_ENV=local');
check('LOCAL rejects hosted TEST client ID', rejects(fn()=>new BillingClient($transport),RuntimeException::class,503));
echo "$passed/$total TESTS PASSED\n";
exit($passed===$total ? 0 : 1);
