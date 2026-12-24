<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
putenv('MIGRATION_ENV=local');
try {
    require_once __DIR__.'/../config/database.php';
    require_once __DIR__.'/../lib/BillingClient.php';
    require_once __DIR__.'/../lib/BillingNotificationWorker.php';
    $pdo=database_pdo();
    $client=new BillingClient();
    // Read-only configuration check before processing due notifications.
    $client->verifyConfiguration();
    $result=BillingNotificationWorker::run($pdo,[$client,'getSubscriptions']);
    echo 'Billing notifications: '.json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
    // Warn operators about both retryable failures and exhausted events.
    exit(($result['retry'] || $result['failed'])?1:0);
} catch (Throwable $e) {
    // No remote payloads, hosted URLs, secrets or SQL parameter values in logs.
    fwrite(STDERR,'Billing worker failed ('.get_class($e).', code '.$e->getCode().")\n");
    exit(1);
}
