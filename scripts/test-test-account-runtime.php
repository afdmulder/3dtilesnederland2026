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
