<?php
declare(strict_types=1);
// Server CLI, read-only. Does not persist the feature flag or start a checkout.
if (PHP_SAPI !== 'cli') exit(1);
try {
    putenv('MIGRATION_ENV=test');
    require __DIR__.'/../config/database.php';
    require __DIR__.'/../lib/BillingClient.php';
    if (getenv('APP_ENV') !== 'test' || getenv('TEST_ACCOUNT_ENABLED') !== 'true'
        || database_pdo()->query('SELECT DATABASE()')->fetchColumn() !== 'u310942610_3dtiles_test') {
        throw new RuntimeException('TEST scope required');
    }
    // Process-only override, allowing credential validation before feature activation.
    putenv('BILLING_ENABLED=true');
    if (!TestAccountRuntime::billingConfigured(getenv('APP_ENV'),getenv('BILLING_ENABLED'),
        getenv('BILLING_API_URL'),getenv('BILLING_CLIENT_ID'),getenv('BILLING_CLIENT_SECRET'),
        getenv('BILLING_CALLBACK_ENABLED'))) throw new RuntimeException('Invalid TEST billing configuration');
    if (getenv('BILLING_CALLBACK_ENABLED') === 'true' && !TestAccountRuntime::testCallbackConfiguredFromEnv()) {
        throw new RuntimeException('Invalid TEST callback configuration');
    }
    (new BillingClient())->verifyConfiguration();
    echo "PASS | TEST database, billing health, ready, application=3dtilesnederland-test, product=standard\n";
} catch (Throwable $e) {
    fwrite(STDERR,"FAIL | TEST billing configuration or connectivity (code ".(int)$e->getCode().")\n");
    exit(1);
}
