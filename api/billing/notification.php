<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    if (PHP_SAPI !== 'cli-server' && !(defined('TILES_TEST_BILLING_CALLBACK_ENTRYPOINT')
        && TILES_TEST_BILLING_CALLBACK_ENTRYPOINT === true)) {
        throw new RuntimeException('Protected callback endpoint only',403);
    }
    require_once __DIR__.'/../../config/bootstrap.php';
    require_once __DIR__.'/../../lib/BillingNotificationInbox.php';
    $local = PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'local'
        && getenv('BILLING_ENABLED') === 'true' && getenv('BILLING_CALLBACK_ENABLED') === 'true';
    if (!$local && !TestAccountRuntime::testCallbackAllowedFromEnv()) {
        throw new RuntimeException('Callback disabled',503);
    }
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {
        header('Allow: POST');
        throw new RuntimeException('Method not allowed',405);
    }
    $contentType=strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'',2)[0]));
    if ($contentType!=='application/json') throw new RuntimeException('Unsupported media type',415);
    $raw=file_get_contents('php://input',false,null,0,BillingNotificationInbox::MAX_BODY_BYTES+1);
    if ($raw===false) throw new RuntimeException('Cannot read callback',400);
    $timestamp=$_SERVER['HTTP_X_BILLING_TIMESTAMP']??'';
    $signature=$_SERVER['HTTP_X_BILLING_SIGNATURE']??'';
    $secret=getenv('BILLING_CALLBACK_SECRET')?:'';
    $now=time();
    // Reject invalid notices before making a database connection.
    BillingNotificationInbox::verify($raw,$timestamp,$signature,$secret,$now);
    require_once __DIR__.'/../../config/database.php';
    $created=BillingNotificationInbox::accept(database_pdo(),$raw,$timestamp,$signature,$secret,$now);
    http_response_code($created?202:200);
    echo json_encode(['ok'=>true,'duplicate'=>!$created],JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    $code=$e instanceof RuntimeException && in_array($e->getCode(),[400,401,403,405,409,413,415,503],true)
        ? $e->getCode() : 500;
    if ($code>=500 || $code===409) error_log('Billing notification rejected: HTTP '.$code);
    http_response_code($code);
    echo json_encode(['ok'=>false,'error'=>'Billing notification rejected']);
}
