<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/CloudflareKvService.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$passed = 0;
$failed = 0;

//--------------------------------------------------
// Register test result
//--------------------------------------------------

function check(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

function rejects(callable $action, string $class, string $message, string $label, int $code = 0): void
{
    try {
        $action();
        check(false, $label);
    } catch (Throwable $e) {
        check($e instanceof $class && $e->getMessage() === $message && $e->getCode() === $code, $label);
    }
}

//--------------------------------------------------
// Use synthetic configuration only; never load secrets
//--------------------------------------------------

$configuration = [
    'APP_ENV' => 'local',
    'CLOUDFLARE_ACCOUNT_ID' => '998a2a5d38a6403d2b7c5f12b023b5c9',
    'CLOUDFLARE_KV_NAMESPACE_ID' => 'fe8156715abd4e98adab85ab9eca8b20',
    'CLOUDFLARE_API_TOKEN' => 'synthetic-test-token-not-a-credential',
];
$original = [];
foreach ($configuration as $name => $value) {
    $original[$name] = getenv($name);
    putenv("{$name}={$value}");
}

try {
    echo "\n=== Configuration validation ===\n\n";
    $cases = [
        ['APP_ENV', false, 'Cloudflare KV service requires an authorized environment.'],
        ['APP_ENV', '', 'Cloudflare KV service requires an authorized environment.'],
        ['APP_ENV', 'test', 'Cloudflare KV service requires an authorized environment.'],
        ['APP_ENV', 'prod', 'Cloudflare KV service requires an authorized environment.'],
        ['APP_ENV', 'LOCAL', 'Cloudflare KV service requires an authorized environment.'],
    ];
    foreach (['CLOUDFLARE_ACCOUNT_ID' => 'Cloudflare account identity mismatch.', 'CLOUDFLARE_KV_NAMESPACE_ID' => 'Cloudflare namespace identity mismatch.'] as $name => $message) {
        foreach ([false, '', str_repeat('0', 32), strtoupper($configuration[$name])] as $value) {
            $cases[] = [$name, $value, $message];
        }
    }
    foreach ([false, '', ' ', "abc\r\ndef", "abc\tdef", 'abc def', 'é'] as $value) {
        $cases[] = ['CLOUDFLARE_API_TOKEN', $value, 'Invalid or missing Cloudflare API token.'];
    }
    foreach ($cases as $i => [$name, $value, $message]) {
        putenv($value === false ? $name : "{$name}={$value}");
        rejects(fn() => new CloudflareKvService(), RuntimeException::class, $message, "Reject configuration case " . ($i + 1) . " ({$name})");
        putenv("{$name}={$configuration[$name]}");
    }
    if (!extension_loaded('curl')) {
        rejects(fn() => new CloudflareKvService(), RuntimeException::class, 'PHP cURL extension is unavailable.', 'Reject missing cURL');
        throw new RuntimeException('cURL required for remaining tests.');
    }
    $service = new CloudflareKvService();
    check(true, 'Valid synthetic configuration initializes');

    //--------------------------------------------------
    // Test private validation without invoking transport
    //--------------------------------------------------

    echo "\n=== KV key validation ===\n\n";
    $validator = new ReflectionMethod(CloudflareKvService::class, 'validateKey');
    $key = hash('sha256', 'offline-test');
    $validator->invoke($service, $key);
    check(true, 'Accept lowercase SHA-256 key');
    foreach (['', str_repeat('a', 63), str_repeat('a', 65), str_repeat('g', 64), strtoupper($key), $key . "\n", 'a/b', '../key', 'abc%20def'] as $i => $invalid) {
        foreach (['get', 'put', 'delete'] as $method) {
            rejects(fn() => $method === 'put' ? $service->put($invalid, ['active' => false]) : $service->$method($invalid), InvalidArgumentException::class, 'Invalid Cloudflare KV key.', "Reject invalid key " . ($i + 1) . " in {$method}");
        }
    }

    echo "\n=== JSON input validation ===\n\n";
    foreach ([[], [1, 2]] as $i => $value) {
        rejects(fn() => $service->put($key, $value), InvalidArgumentException::class, 'Cloudflare KV value must be an associative array.', 'Reject list ' . ($i + 1));
    }
    $recursive = [];
    $recursive['self'] = &$recursive;
    $deep = ['end' => true];
    for ($i = 0; $i < 70; $i++) {
        $deep = ['nested' => $deep];
    }
    foreach ([['bad' => "\xff"], ['bad' => INF], ['bad' => NAN], $recursive, $deep] as $i => $value) {
        rejects(fn() => $service->put($key, $value), InvalidArgumentException::class, 'Unable to encode Cloudflare KV value.', 'Reject unencodable JSON ' . ($i + 1));
    }

    //--------------------------------------------------
    // Exercise response validators with synthetic responses
    //--------------------------------------------------

    echo "\n=== HTTP and mutation response validation ===\n\n";
    $status = new ReflectionMethod(CloudflareKvService::class, 'requireSuccessfulStatus');
    foreach ([200, 201, 204, 299] as $code) {
        $status->invoke($service, $code);
        check(true, "Accept HTTP {$code}");
    }
    foreach ([0, 199, 300, 301, 400, 401, 403, 404, 429, 500, 503] as $code) {
        rejects(fn() => $status->invoke($service, $code), RuntimeException::class, "Cloudflare HTTP error: {$code}", "Reject HTTP {$code}", $code);
    }
    $mutation = new ReflectionMethod(CloudflareKvService::class, 'requireSuccessfulMutation');
    $mutation->invoke($service, ['status' => 200, 'body' => '{"success":true,"result":null}']);
    check(true, 'Accept successful mutation envelope');
    foreach (['', '{', "\xff"] as $i => $body) {
        rejects(fn() => $mutation->invoke($service, ['status' => 200, 'body' => $body]), RuntimeException::class, 'Invalid Cloudflare API response.', 'Reject malformed response ' . ($i + 1));
    }
    foreach (['null', '[]', '{}', '{"success":false}', '{"success":1}', '{"success":"true"}'] as $i => $body) {
        rejects(fn() => $mutation->invoke($service, ['status' => 200, 'body' => $body]), RuntimeException::class, 'Cloudflare KV mutation failed.', 'Reject unsuccessful envelope ' . ($i + 1));
    }
    rejects(fn() => $mutation->invoke($service, ['status' => 429, 'body' => '{"success":true}']), RuntimeException::class, 'Cloudflare HTTP error: 429', 'HTTP error takes precedence over success envelope', 429);
} catch (Throwable $e) {
    check(false, 'Unexpected test interruption (' . get_class($e) . ')');
} finally {
    foreach ($original as $name => $value) {
        putenv($value === false ? $name : "{$name}={$value}");
    }
}

echo "\nPassed: {$passed}\nFailed: {$failed}\n";
echo 'Result: ' . ($failed === 0 ? 'OK' : 'FAILED') . PHP_EOL;
exit($failed === 0 ? 0 : 1);
