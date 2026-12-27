<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/../lib/ApiKeyWebRuntime.php';
require __DIR__.'/../lib/CloudflareKvService.php';

$count=0;
function check(bool $ok,string $label): void {
    global $count;
    if (!$ok) throw new RuntimeException('FAIL | '.$label);
    ++$count;
    echo 'PASS | '.$label.PHP_EOL;
}
$cfg=[
    'APP_ENV'=>'test','TEST_ACCOUNT_ENABLED'=>'true','TEST_API_KEYS_ENABLED'=>'true',
    'TEST_KEY_SYNC_ENABLED'=>'true','DB_NAME'=>'u310942610_3dtiles_test',
    'CLOUDFLARE_ACCOUNT_ID'=>ApiKeyRuntime::ACCOUNT_ID,
    'CLOUDFLARE_KV_NAMESPACE_ID'=>ApiKeyRuntime::TEST_NAMESPACE,
    'TILESETS_API_BASE_URL'=>'https://api-test.3dtiles.nl',
    'CLOUDFLARE_API_TOKEN'=>'synthetic-not-a-credential'
];
$host='test.3dtilesnederland.nl';
$allows=fn($sapi='litespeed',$entry=true,$hostname=null,$config=null)=>
    ApiKeyWebRuntime::allows($sapi,$entry,$hostname??$host,$config??$cfg);
foreach (['litespeed','fpm-fcgi','cgi-fcgi','apache2handler'] as $sapi)
    check($allows($sapi),'Hosted TEST '.$sapi);
foreach (['cli','cli-server','unknown'] as $sapi)
    check(!$allows($sapi),'Reject TEST '.$sapi);
check(!$allows('litespeed',false),'Reject missing trusted wrapper');
foreach (['www.test.3dtilesnederland.nl','test.3dtilesnederland.nl:443','3dtilesnederland.nl','localhost',''] as $hostname)
    check(!$allows('litespeed',true,$hostname),'Reject host '.$hostname);
foreach ($cfg as $key=>$value) {
    $missing=$cfg;unset($missing[$key]);
    check(!$allows('litespeed',true,$host,$missing),'Reject missing '.$key);
    check(!$allows('litespeed',true,$host,array_replace($cfg,[$key=>''])),'Reject empty '.$key);
    if ($key==='CLOUDFLARE_API_TOKEN') continue;
    check(!$allows('litespeed',true,$host,array_replace($cfg,[$key=>'false'])),'Reject invalid '.$key);
}
foreach ([
    'APP_ENV'=>'prod','DB_NAME'=>ApiKeyRuntime::database('local'),
    'CLOUDFLARE_KV_NAMESPACE_ID'=>ApiKeyRuntime::LOCAL_NAMESPACE,
    'TILESETS_API_BASE_URL'=>'https://api-local.3dtiles.nl',
    'CLOUDFLARE_API_TOKEN'=>"invalid\nvalue"
] as $key=>$value) {
    check(!$allows('litespeed',true,$host,array_replace($cfg,[$key=>$value])),'Reject cross-scope '.$key);
}
check(ApiKeyWebRuntime::allows('cli-server',false,'localhost',['APP_ENV'=>'local']),'LOCAL developer server unchanged');
check(!ApiKeyWebRuntime::allows('litespeed',true,$host,['APP_ENV'=>'local']),'Reject LOCAL in hosted PHP');
check(!ApiKeyWebRuntime::entrypointAllowed('test',false),'TEST endpoints require dedicated wrapper');
check(ApiKeyWebRuntime::entrypointAllowed('test',true),'Dedicated TEST wrapper accepted');
check(ApiKeyWebRuntime::entrypointAllowed('local',false),'LOCAL router unchanged');
check(!ApiKeyWebRuntime::entrypointAllowed('prod',true),'PROD entrypoint rejected');
check(ApiKeyWebRuntime::databaseMatches('test',ApiKeyRuntime::database('test')),'Actual TEST DB accepted');
check(!ApiKeyWebRuntime::databaseMatches('test',ApiKeyRuntime::database('local')),'Actual LOCAL DB rejected for TEST');
check(!ApiKeyWebRuntime::databaseMatches('test',false),'Missing actual DB rejected');
check(!ApiKeyWebRuntime::databaseMatches('prod','u310942610_3dtiles_prod'),'No PROD database');
check(ApiKeyWebRuntime::databaseMatches('local',ApiKeyRuntime::database('local')),'Actual LOCAL DB accepted');
foreach ($cfg as $key=>$value) putenv($key.'='.$value);
putenv('MIGRATION_ENV=test');
define('TILES_TEST_ENTRYPOINT',true);
define('TILES_TEST_KEY_ENTRYPOINT',true);
$_SERVER['HTTP_HOST']=$host;
check(!ApiKeyWebRuntime::requestAllowed(),'CLI cannot use HTTP entrypoint');
check(!ApiKeyRuntime::syncAllowed(),'HTTP markers do not enable KV worker');
$blocked=false;
try { new CloudflareKvService(); } catch (RuntimeException $e) {
    $blocked=$e->getMessage()==='Cloudflare KV service requires an authorized environment.';
}
check($blocked,'HTTP markers cannot construct KV service');
echo "$count TESTS PASSED".PHP_EOL;
