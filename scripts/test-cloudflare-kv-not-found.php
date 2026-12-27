<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

//--------------------------------------------------
// Load an isolated copy with simulated transport
//--------------------------------------------------

$source = file_get_contents(__DIR__ . '/../lib/CloudflareKvService.php');
if ($source === false) {
    throw new RuntimeException('Unable to read service source.');
}

// The isolated source is loaded from a temporary directory.
require_once __DIR__ . '/../lib/ApiKeyRuntime.php';
$source = str_replace("require_once __DIR__ . '/ApiKeyRuntime.php';", '', $source, $runtimeIncludes);
if ($runtimeIncludes !== 1) {
    throw new RuntimeException('Unexpected runtime include.');
}

$pattern = '/private function request\(\s*string \$method,\s*string \$key,\s*\?string \$body = null\s*\): array \{/';
$replacement = <<<'CODE'
private function request(
        string $method,
        string $key,
        ?string $body = null
    ): array {
        if ($method !== 'GET') {
            throw new LogicException('Unexpected request method.');
        }
        return $GLOBALS['kvTestResponse'];
    }

    private function disabledOriginalRequest(
        string $method,
        string $key,
        ?string $body = null
    ): array {
CODE;
$source = preg_replace_callback($pattern, static fn() => $replacement, $source, -1, $count);
if ($source === null || $count !== 1) {
    throw new RuntimeException('Unable to isolate transport.');
}
$tmp = tempnam(sys_get_temp_dir(), 'kv404_');
if ($tmp === false) {
    throw new RuntimeException('Unable to create temporary source.');
}
$passed = 0;
$failed = 0;
try {
    if (file_put_contents($tmp, $source) !== strlen($source)) {
        throw new RuntimeException('Unable to write temporary source.');
    }
    require $tmp;
    $service = (new ReflectionClass(CloudflareKvService::class))->newInstanceWithoutConstructor();
    $key = hash('sha256', 'offline-404-test');

    //--------------------------------------------------
    // Exercise the actual get method
    //--------------------------------------------------

    $cases = [
        ['Missing key', '{"success":false,"errors":[{"code":10009}]}', true],
        ['Missing namespace', '{"success":false,"errors":[{"code":10013}]}', false],
        ['Unknown error code', '{"success":false,"errors":[{"code":99999}]}', false],
        ['Invalid JSON', '{invalid', false],
        ['Empty response', '', false],
        ['Multiple errors', '{"success":false,"errors":[{"code":10009},{"code":10013}]}', false],
        ['Missing error code', '{"success":false,"errors":[{}]}', false],
        ['String error code', '{"success":false,"errors":[{"code":"10009"}]}', false],
        ['Missing success field', '{"errors":[{"code":10009}]}', false],
        ['Successful envelope', '{"success":true,"errors":[{"code":10009}]}', false],
    ];
    foreach ($cases as [$label, $body, $missing]) {
        $GLOBALS['kvTestResponse'] = ['status' => 404, 'body' => $body];
        try {
            $ok = $service->get($key) === null && $missing;
        } catch (Throwable $e) {
            $ok = !$missing && $e instanceof CloudflareKvHttpException
                && $e->getCode() === 404 && $e->getMessage() === 'Cloudflare HTTP error: 404';
        }
        if ($ok) {
            $passed++;
            echo "[PASS] {$label}\n";
        } else {
            $failed++;
            echo "[FAIL] {$label}\n";
        }
    }
} finally {
    unset($GLOBALS['kvTestResponse']);
    if (!unlink($tmp)) {
        $failed++;
        echo "[FAIL] Temporary source cleanup\n";
    }
}
echo "\nPassed: {$passed}\nFailed: {$failed}\nResult: " . ($failed === 0 ? 'OK' : 'FAILED') . "\n";
exit($failed === 0 ? 0 : 1);
