<?php

declare(strict_types=1);

/************************************************************************
 * 3DTilesNederland Cloudflare KV integration test (LOCAL / TEST only)
 ************************************************************************/

if (PHP_SAPI !== 'cli') { exit(1); }
putenv('MIGRATION_ENV=local');
ini_set('zend.exception_ignore_args', '1');
require __DIR__ . '/../config/bootstrap.php';
require __DIR__ . '/../lib/CloudflareKvService.php';

$passed = 0;
$failed = 0;
$owned = false;
$service = null;
$key = '';

function check(bool $condition, string $label): void
{
    global $passed;
    if (!$condition) { throw new RuntimeException($label); }
    ++$passed;
    echo "[PASS] {$label}\n";
}

//--------------------------------------------------
// Poll reads only; never retry mutations automatically
//--------------------------------------------------
function awaitValue(CloudflareKvService $service, string $key, ?array $expected): bool
{
    $deadline = hrtime(true) + 180_000_000_000;
    do {
        $actual = $service->get($key);
        if ($actual === $expected) { return true; }
        if (hrtime(true) >= $deadline) { return false; }
        sleep(5);
    } while (true);
}

try {
    $service = new CloudflareKvService();
    $key = hash('sha256', random_bytes(32));
    check(strlen($key) === 64, 'Generate temporary SHA-256 key');
    check($service->get($key) === null, 'Temporary record does not exist');
    echo "Temporary KV key: {$key}\n";

    //--------------------------------------------------
    // Never grant access, even during the active test
    //--------------------------------------------------
    $value = [
        'account_id' => 0,
        'api_key_id' => 'integration-test',
        'sync_version' => 1,
        'active' => true,
        'allowed_origins' => [],
        'allowed_datasets' => [],
        'expires_at' => '2000-01-01T00:00:00Z'
    ];
    $owned = true; // A timed-out PUT may still have succeeded.
    $service->put($key, $value);
    check(true, 'Create temporary record');
    check(awaitValue($service, $key, $value), 'Read exact initial record');
    sleep(2);
    $value['sync_version'] = 2;
    $service->put($key, $value);
    check(true, 'Update synchronization version');
    check(awaitValue($service, $key, $value), 'Read exact updated record');
    sleep(2);
    $value['active'] = false;
    $value['sync_version'] = 3;
    $service->put($key, $value);
    check(true, 'Deactivate temporary record');
    check(awaitValue($service, $key, $value), 'Read exact deactivated record');
    sleep(2);
    $service->delete($key);
    check(true, 'Delete temporary record');
    check(awaitValue($service, $key, null), 'Confirm temporary record absent');
    $owned = false;
} catch (Throwable $e) {
    ++$failed;
    echo '[FAIL] ' . get_class($e) . ' (code ' . $e->getCode() . ")\n";
    // Do not print arbitrary exception messages or traces containing credentials.
} finally {
    if ($owned && $service !== null) {
        echo "Attempting cleanup of temporary key: {$key}\n";
        try {
            sleep(2);
            $service->delete($key);
            if (!awaitValue($service, $key, null)) {
                throw new RuntimeException('Cleanup not confirmed.');
            }
            echo "Cleanup: OK\n";
        } catch (Throwable $e) {
            ++$failed;
            echo "Cleanup: FAILED — inspect temporary key in TEST namespace.\n";
        }
    }
}
echo "\nPassed: {$passed}\nFailed: {$failed}\nResult: " . ($failed === 0 && $passed === 10 ? 'OK' : 'FAILED') . "\n";
exit($failed === 0 && $passed === 10 ? 0 : 1);
