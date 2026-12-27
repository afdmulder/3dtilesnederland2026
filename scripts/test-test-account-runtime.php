<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/TestAccountRuntime.php';
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL | '.$label);
    echo 'PASS | '.$label.PHP_EOL;
}
$h='test.3dtilesnederland.nl';
check(TestAccountRuntime::allows('local','cli-server',false,false,'127.0.0.1:8080'),'Existing LOCAL');
foreach (['litespeed','fpm-fcgi','cgi-fcgi','apache2handler'] as $sapi) {
    check(TestAccountRuntime::allows('test',$sapi,true,'true',$h),'Explicit TEST '.$sapi);
}
foreach ([['test','litespeed',false,'true',$h],['test','litespeed',true,'false',$h],
    ['test','litespeed',true,'true','3dtilesnederland.nl'],['test','cli',true,'true',$h],
    ['test','cli-server',true,'true',$h],['prod','litespeed',true,'true',$h],
    ['local','litespeed',true,'true',$h],[false,'litespeed',true,'true',$h]] as $i=>$args) {
    check(!TestAccountRuntime::allows(...$args),'Blocked environment '.$i);
}
$t=str_repeat('a',64);
check(TestAccountRuntime::link('test','verify-email',$t)==='https://'.$h.'/api/account/verify-email.php#token='.$t,'TEST verification link');
check(TestAccountRuntime::link('test','reset-password',$t)==='https://'.$h.'/api/account/reset-password.php#token='.$t,'TEST reset link');
check(TestAccountRuntime::link('local','verify-email',$t)==='http://127.0.0.1:8080/api/account/verify-email.php#token='.$t,'LOCAL link unchanged');
foreach ([['prod','verify-email',$t],['test','../invalid',$t],['test','verify-email','bad']] as $i=>$args) {
    try { TestAccountRuntime::link(...$args); $blocked=false; }
    catch (LogicException $e) { $blocked=true; }
    check($blocked,'Blocked link '.$i);
}

$testRedirect='https://test.3dtilesnederland.nl/api/account/google-callback.php';
$localRedirect='http://127.0.0.1:8080/api/account/google-callback.php';
$testArgs=['test','litespeed',true,'true',$h,'true','client','secret',$testRedirect];
check(TestAccountRuntime::googleConfig(...$testArgs)['redirect']===$testRedirect,'Google TEST exact redirect');
check(TestAccountRuntime::googleConfig('local','cli-server',false,false,'127.0.0.1:8080','true','client','secret',$localRedirect)['redirect']===$localRedirect,'Google LOCAL unchanged');
foreach ([0=>['prod','local'],1=>['cli','cli-server'],2=>[false],3=>['false',false],4=>['3dtilesnederland.nl'],5=>['false',false],6=>['',false],7=>['',false],8=>[$localRedirect,$testRedirect.'/', 'http://test.3dtilesnederland.nl/api/account/google-callback.php']] as $i=>$values) {
    foreach ($values as $v) {
        $args=$testArgs;$args[$i]=$v;$rejected=false;
        try {TestAccountRuntime::googleConfig(...$args);} catch (DomainException|RuntimeException $e) {$rejected=true;}
        check($rejected,'Google rejects config field '.$i);
    }
}

$url='https://billing-test.urbanpixels.nl/api/v1';
check(TestAccountRuntime::billingDatabase('test')==='u310942610_3dtiles_test','TEST billing DB');
check(TestAccountRuntime::billingDatabase('local')==='u310942610_3dtiles_local','LOCAL billing DB');
$cfg=['test','true',$url,'3dtilesnederland-test','unit-secret','false'];
check(TestAccountRuntime::billingConfigured(...$cfg),'TEST billing enabled in exact scope');
foreach ([0=>['prod','local'],1=>['false'],2=>['http://127.0.0.1/api/v1','https://other.invalid/api/v1'],3=>['3dtilesnederland-local','3dtilesnederland','3dcitytour'],4=>['','bad secret'],5=>['invalid',false]] as $i=>$values) {
    foreach ($values as $v) {
        $args=$cfg;$args[$i]=$v;
        check(!TestAccountRuntime::billingConfigured(...$args),'TEST billing config rejects field '.$i);
    }
}
check(TestAccountRuntime::billingConfigured('local','true',$url,'3dtilesnederland-local','local-secret',false),'LOCAL billing unchanged');
$reconcile=['test','litespeed',true,'true',$h,'true',$url,'3dtilesnederland-test','unit-secret','false'];
check(TestAccountRuntime::billingReconciliationAllowed(...$reconcile),'Protected TEST reconciliation');
foreach ([0=>['prod'],1=>['cli','cli-server'],2=>[false],3=>['false'],4=>['3dtilesnederland.nl'],5=>['false'],6=>['https://other.invalid/api/v1'],7=>['3dtilesnederland-local','3dtilesnederland'],8=>[''],9=>['invalid',false]] as $i=>$values) {
    foreach ($values as $v) {
        $args=$reconcile;$args[$i]=$v;
        check(!TestAccountRuntime::billingReconciliationAllowed(...$args),'TEST reconciliation rejects field '.$i);
    }
}
check(TestAccountRuntime::billingReconciliationAllowed('local','cli',false,false,'',false,false,false,false,false),'LOCAL worker unchanged');

$callbackSecret=str_repeat('a',64);
$enabledCfg=$cfg;
$enabledCfg[5]='true';
check(TestAccountRuntime::billingConfigured(...$enabledCfg),'TEST dashboard remains available with callback enabled');
$enabledReconcile=$reconcile;
$enabledReconcile[9]='true';
check(TestAccountRuntime::billingReconciliationAllowed(...$enabledReconcile),'Protected HTTP reconciliation remains available');
$args=['test','litespeed',true,'true',$h,'true',$url,'3dtilesnederland-test','unit-secret','true',$callbackSecret];
foreach (['litespeed','fpm-fcgi','cgi-fcgi','apache2handler'] as $sapi) {
    $candidate=$args; $candidate[1]=$sapi;
    check(TestAccountRuntime::testCallbackAllowed(...$candidate),'TEST callback '.$sapi);
}
foreach ([0=>['prod','local',false],1=>['cli','cli-server'],2=>[false],3=>['false',false],
    4=>['3dtilesnederland.nl','localhost'],5=>['false'],6=>['https://other.invalid/api/v1'],
    7=>['3dtilesnederland','3dtilesnederland-local'],8=>[''],9=>['false',false],
    10=>['',false,'bad',str_repeat('z',64)]] as $i=>$values) {
    foreach ($values as $v) {
        $candidate=$args; $candidate[$i]=$v;
        check(!TestAccountRuntime::testCallbackAllowed(...$candidate),'TEST callback rejects field '.$i);
    }
}
$worker=['test','cli',false,'true','','true',$url,'3dtilesnederland-test','unit-secret','true',true,$callbackSecret];
check(TestAccountRuntime::billingReconciliationAllowed(...$worker),'Explicit TEST CLI worker');
foreach ([0=>['prod'],1=>['cli-server','litespeed'],3=>['false'],5=>['false'],
    6=>['https://other.invalid/api/v1'],7=>['3dtilesnederland-local'],8=>[''],9=>['false'],
    10=>[false],11=>['',false,'bad']] as $i=>$values) {
    foreach ($values as $v) {
        $candidate=$worker; $candidate[$i]=$v;
        check(!TestAccountRuntime::billingReconciliationAllowed(...$candidate),'TEST worker rejects field '.$i);
    }
}
