<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
if (!putenv('MIGRATION_ENV=test')) exit(1);
define('TILES_TEST_BILLING_WORKER', true);
try {
    require_once __DIR__.'/../config/database.php';
    require_once __DIR__.'/../lib/BillingClient.php';
    require_once __DIR__.'/../lib/BillingNotificationWorker.php';
    if (!TestAccountRuntime::testWorkerAllowed()) throw new RuntimeException('TEST callback disabled');
    $pdo = database_pdo();
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'u310942610_3dtiles_test') {
        throw new RuntimeException('TEST database required');
    }
    $client = new BillingClient();
    $client->verifyConfiguration();
    $result = BillingNotificationWorker::run($pdo, [$client,'getSubscriptions'], 20);
    echo gmdate('c').' TEST billing notifications: '.json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
    exit(($result['retry'] || $result['failed']) ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR,gmdate('c')." TEST billing worker failed (code ".(int)$e->getCode().")\n");
    exit(1);
}
