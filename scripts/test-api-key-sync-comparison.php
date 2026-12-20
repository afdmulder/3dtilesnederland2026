<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { exit(1); }
ini_set('zend.exception_ignore_args', '1');
require_once __DIR__ . '/../lib/ApiKeySyncService.php';

//--------------------------------------------------
// Synthetic configuration and assertion helper
//--------------------------------------------------
$expected = [
    'account_id' => 42,
    'api_key_id' => 'synthetic-test-id',
    'sync_version' => 7,
    'active' => true,
    'allowed_origins' => ['https://a.example', 'https://b.example'],
    'allowed_datasets' => ['buildings', 'trees'],
    'expires_at' => '2099-01-01T00:00:00Z'
];
$passed = $failed = 0;
$check = static function (string $label, ?array $actual, string $status, array $differences = []) use ($expected, &$passed, &$failed): void {
    $before = $actual;
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
    try {
        $result = ApiKeySyncService::compareConfigurations($expected, $actual);
        $ok = $result === ['status' => $status, 'differences' => $differences] && $actual === $before;
    } catch (Throwable $e) {
        $ok = false;
    } finally {
        restore_error_handler();
    }
    if ($ok) { ++$passed; } else { ++$failed; }
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
};

//--------------------------------------------------
// Missing, identical and reordered configurations
//--------------------------------------------------
$check('Missing configuration', null, 'missing');
$check('Identical configuration', $expected, 'synchronized');
$check('Reordered fields', array_reverse($expected, true), 'synchronized');
$check('Reordered origins', array_replace($expected, ['allowed_origins' => array_reverse($expected['allowed_origins'])]), 'synchronized');
$check('Reordered datasets', array_replace($expected, ['allowed_datasets' => array_reverse($expected['allowed_datasets'])]), 'synchronized');
$check('Unknown field ignored', $expected + ['unknown' => 'synthetic-secret'], 'synchronized');
$check('Empty configuration', [], 'different', array_keys($expected));

//--------------------------------------------------
// Missing fields and strict value comparison
//--------------------------------------------------
foreach ($expected as $field => $value) {
    $actual = $expected;
    unset($actual[$field]);
    $check('Missing ' . $field, $actual, 'different', [$field]);
    $check('Null ' . $field, array_replace($expected, [$field => null]), 'different', [$field]);
}
$variants = [
    'account_id' => [43, '42'],
    'api_key_id' => ['other-id', 42],
    'sync_version' => [6, 8, '7'],
    'active' => [false, 1, 'true'],
    'allowed_origins' => [[], ['https://a.example'], ['https://a.example','https://b.example','https://b.example'], ['a'=>'https://a.example','b'=>'https://b.example'], 'https://a.example', [42,'https://b.example']],
    'allowed_datasets' => [[], ['buildings'], ['buildings','trees','trees'], ['a'=>'buildings','b'=>'trees'], 'buildings', ['buildings',42]],
    'expires_at' => ['2000-01-01T00:00:00Z', 42]
];
foreach ($variants as $field => $values) {
    foreach ($values as $i => $value) {
        $check('Different ' . $field . ' case ' . ($i+1), array_replace($expected, [$field => $value]), 'different', [$field]);
    }
}
//--------------------------------------------------
// Reject invalid list elements without PHP warnings
//--------------------------------------------------
$invalidElements = [
    'nested array' => ['invalid'],
    'object' => new stdClass(),
    'null' => null,
    'boolean' => true,
    'float' => 1.5
];
foreach (['allowed_origins', 'allowed_datasets'] as $field) {
    foreach ($invalidElements as $label => $element) {
        $actual = $expected;
        $actual[$field][] = $element;
        $check('Invalid ' . $field . ': ' . $label, $actual, 'different', [$field]);
    }
}
$check('Multiple differences, field names only', array_replace($expected, ['active'=>false,'api_key_id'=>'synthetic-secret','expires_at'=>'2000-01-01T00:00:00Z']), 'different', ['api_key_id','active','expires_at']);
echo "\nPassed: $passed\nFailed: $failed\nResult: " . ($failed === 0 ? 'OK' : 'FAILED') . PHP_EOL;
exit($failed === 0 ? 0 : 1);
