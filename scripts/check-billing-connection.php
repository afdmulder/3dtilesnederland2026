<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
try {
    // Intentionally local only: use local .env, not deployed environment files.
    putenv('MIGRATION_ENV=local');
    require __DIR__.'/../config/bootstrap.php';
    require __DIR__.'/../lib/BillingClient.php';
    if (getenv('APP_ENV') !== 'local') throw new RuntimeException('Local environment required');
    $client = new BillingClient();
    $client->verifyConfiguration();
    echo "PASS | Billing health, ready, application=3dtilesnederland-local, product=standard\n";
} catch (Throwable $e) {
    // Never print secrets, external response bodies, or hosted session URLs.
    fwrite(STDERR, 'FAIL | Billing configuration or connectivity (code '.(int)$e->getCode().")\n");
    exit(1);
}
