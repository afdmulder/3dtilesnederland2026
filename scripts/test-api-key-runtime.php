<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/../lib/ApiKeyRuntime.php';
require __DIR__.'/../lib/CloudflareKvService.php';

$count = 0;
function check(bool $value, string $label): void {
    global $count;
    if (!$value) throw new RuntimeException('FAIL | '.$label);
    ++$count;
    echo 'PASS | '.$label.PHP_EOL;
}
function rejects(callable $fn, string $message, string $label): void {
    $rejected = false;
    try { $fn(); }
    catch (RuntimeException $e) { $rejected = $e->getMessage() === $message; }
    check($rejected, $label);
}
$config = [
    'APP_ENV'=>'test', 'MIGRATION_ENV'=>'test', 'TEST_ACCOUNT_ENABLED'=>'true',
    'TEST_KEY_SYNC_ENABLED'=>'true', 'DB_NAME'=>'u310942610_3dtiles_test',
    'CLOUDFLARE_ACCOUNT_ID'=>'998a2a5d38a6403d2b7c5f12b023b5c9',
    'CLOUDFLARE_KV_NAMESPACE_ID'=>'7a7fbf3771a544ec8a757aac9d4d7901',
    'TILESETS_API_BASE_URL'=>'https://api-test.3dtiles.nl',
    'CLOUDFLARE_API_TOKEN'=>'synthetic-not-a-credential'
];
check(ApiKeyRuntime::testSyncAllowed('cli',true,$config),'Explicit TEST CLI config');
foreach (['cli-server','litespeed','fpm-fcgi','cgi-fcgi','apache2handler'] as $sapi) {
    check(!ApiKeyRuntime::testSyncAllowed($sapi,true,$config),'Reject TEST '.$sapi);
}
check(!ApiKeyRuntime::testSyncAllowed('cli',false,$config),'Reject missing TEST entrypoint');
foreach ($config as $key=>$value) {
    foreach ([false,'','invalid'] as $invalid) {
        if ($key==='CLOUDFLARE_API_TOKEN' && $invalid==='invalid') continue;
        check(!ApiKeyRuntime::testSyncAllowed('cli',true,array_replace($config,[$key=>$invalid])),
            'Reject invalid '.$key);
    }
}
foreach ([
    'APP_ENV'=>'prod', 'MIGRATION_ENV'=>'local', 'DB_NAME'=>'u310942610_3dtiles_local',
    'CLOUDFLARE_KV_NAMESPACE_ID'=>ApiKeyRuntime::LOCAL_NAMESPACE,
    'TILESETS_API_BASE_URL'=>'https://api-local.3dtiles.nl',
    'CLOUDFLARE_API_TOKEN'=>"bad\nvalue"
] as $key=>$value) {
    check(!ApiKeyRuntime::testSyncAllowed('cli',true,array_replace($config,[$key=>$value])),
        'Reject cross-scope '.$key);
}
check(ApiKeyRuntime::database('local')!==ApiKeyRuntime::database('test'),'Distinct DB');
check(ApiKeyRuntime::namespaceId('local')!==ApiKeyRuntime::namespaceId('test'),'Distinct KV');
check(ApiKeyRuntime::lockName('local')==='3dtilesnederland:local:api-key-sync','LOCAL lock unchanged');
check(ApiKeyRuntime::lockName('test')==='3dtilesnederland:test:api-key-sync','Distinct TEST lock');

foreach ($config as $key=>$value) putenv($key.'='.$value);
check(!ApiKeyRuntime::syncAllowed(),'Missing CLI marker fails closed');
rejects(fn()=>new CloudflareKvService(),'Cloudflare KV service requires an authorized environment.','Unauthorized service rejected');
define('TILES_TEST_KEY_SYNC_WORKER',true);
check(ApiKeyRuntime::syncAllowed(),'Dedicated TEST worker allowed');
$service = new CloudflareKvService(); // no network
check(true,'TEST KV configuration initializes');
putenv('CLOUDFLARE_KV_NAMESPACE_ID='.ApiKeyRuntime::LOCAL_NAMESPACE);
rejects(fn()=>new CloudflareKvService(),'Cloudflare KV service requires an authorized environment.','TEST rejects LOCAL namespace');
rejects(fn()=>$service->get(str_repeat('a',64)),'Cloudflare runtime scope changed.','Service refuses changed scope before HTTP');
putenv('APP_ENV=local');
putenv('CLOUDFLARE_KV_NAMESPACE_ID='.ApiKeyRuntime::TEST_NAMESPACE);
rejects(fn()=>new CloudflareKvService(),'Cloudflare namespace identity mismatch.','LOCAL rejects TEST namespace');
putenv('CLOUDFLARE_KV_NAMESPACE_ID='.ApiKeyRuntime::LOCAL_NAMESPACE);
check(new CloudflareKvService() instanceof CloudflareKvService,'LOCAL configuration unchanged');
echo $count.' TESTS PASSED'.PHP_EOL;
