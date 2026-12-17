<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/ApiKeyGenerator.php';

//--------------------------------------------------
// Require command-line execution
//--------------------------------------------------

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

//--------------------------------------------------
// Initialize test counters
//--------------------------------------------------

$passed = 0;
$failed = 0;

function check(bool $condition, string $description): void
{
    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo "[PASS] {$description}\n";
    } else {
        $failed++;
        echo "[FAIL] {$description}\n";
    }
}

echo "\n";
echo "==================================================\n";
echo "3DTilesNederland - API Key Generator Tests\n";
echo "==================================================\n\n";

//--------------------------------------------------
// Generate an API key
//--------------------------------------------------

$result = ApiKeyGenerator::generate();

check(
    array_keys($result) === [
        'key',
        'key_hash',
        'key_prefix'
    ],
    'Generated result contains expected fields'
);

$key = $result['key'];
$hash = $result['key_hash'];
$prefix = $result['key_prefix'];

//--------------------------------------------------
// Validate generated key
//--------------------------------------------------

check(
    strlen($key) === 22,
    'API key contains exactly 22 characters'
);

check(
    preg_match('/\A[A-Za-z0-9_-]{22}\z/', $key) === 1,
    'API key contains only URL-safe characters'
);

check(
    ApiKeyGenerator::isValid($key),
    'Generated API key passes validation'
);

check(
    !str_contains($key, '='),
    'API key contains no Base64 padding'
);

$decoded = base64_decode(
    strtr($key, '-_', '+/') . '==',
    true
);

check(
    $decoded !== false && strlen($decoded) === 16,
    'API key decodes to exactly 16 bytes'
);

//--------------------------------------------------
// Validate SHA-256 hash
//--------------------------------------------------

check(
    strlen($hash) === 64,
    'SHA-256 hash contains exactly 64 characters'
);

check(
    preg_match('/\A[a-f0-9]{64}\z/', $hash) === 1,
    'SHA-256 hash contains lowercase hexadecimal characters'
);

check(
    $hash === hash('sha256', $key),
    'Generated hash matches independent SHA-256 calculation'
);

check(
    ApiKeyGenerator::hash($key) === $hash,
    'Hash calculation is deterministic'
);

check(
    $hash !== $key,
    'Hash differs from original API key'
);

//--------------------------------------------------
// Validate key prefix
//--------------------------------------------------

check(
    strlen($prefix) === 8,
    'Key prefix contains exactly 8 characters'
);

check(
    $prefix === substr($key, 0, 8),
    'Key prefix matches first 8 characters'
);

//--------------------------------------------------
// Validate accepted key format
//--------------------------------------------------

check(
    ApiKeyGenerator::isValid(str_repeat('A', 22)),
    'Valid uppercase characters accepted'
);

check(
    ApiKeyGenerator::isValid(str_repeat('a', 22)),
    'Valid lowercase characters accepted'
);

check(
    ApiKeyGenerator::isValid(str_repeat('0', 22)),
    'Valid numeric characters accepted'
);

check(
    ApiKeyGenerator::isValid(str_repeat('-', 22)),
    'URL-safe hyphens accepted'
);

check(
    ApiKeyGenerator::isValid(str_repeat('_', 22)),
    'URL-safe underscores accepted'
);

//--------------------------------------------------
// Reject invalid API key formats
//--------------------------------------------------

$invalidKeys = [
    'Empty key'          => '',
    'Too short'          => str_repeat('A', 21),
    'Too long'           => str_repeat('A', 23),
    'Whitespace'        => str_repeat('A', 21) . ' ',
    'Forward slash'     => str_repeat('A', 21) . '/',
    'Plus character'    => str_repeat('A', 21) . '+',
    'Base64 padding'    => str_repeat('A', 21) . '=',
    'Dot character'     => str_repeat('A', 21) . '.',
    'Newline'           => str_repeat('A', 21) . "\n",
    'Null byte'         => str_repeat('A', 21) . "\0",
    'Unicode character' => str_repeat('A', 20) . 'é',
    'URL encoded value' => str_repeat('A', 19) . '%2F',
];

foreach ($invalidKeys as $description => $invalidKey) {
    check(
        !ApiKeyGenerator::isValid($invalidKey),
        "Invalid format rejected: {$description}"
    );

    $exceptionThrown = false;

    try {
        ApiKeyGenerator::hash($invalidKey);
    } catch (InvalidArgumentException $e) {
        $exceptionThrown = true;
    }

    check(
        $exceptionThrown,
        "Hash rejects invalid format: {$description}"
    );
}

//--------------------------------------------------
// Generate 10,000 independent API keys
//--------------------------------------------------

echo "\n";
echo "Generating 10,000 API keys...\n\n";

$iterations = 10000;
$keys = [];
$hashes = [];

$allKeysValid = true;
$allHashesValid = true;
$allPrefixesValid = true;

$startTime = microtime(true);

for ($i = 0; $i < $iterations; $i++) {
    $generated = ApiKeyGenerator::generate();

    $generatedKey = $generated['key'];
    $generatedHash = $generated['key_hash'];
    $generatedPrefix = $generated['key_prefix'];

    $keys[$generatedKey] = true;
    $hashes[$generatedHash] = true;

    if (!ApiKeyGenerator::isValid($generatedKey)) {
        $allKeysValid = false;
    }

    if ($generatedHash !== hash('sha256', $generatedKey)) {
        $allHashesValid = false;
    }

    if ($generatedPrefix !== substr($generatedKey, 0, 8)) {
        $allPrefixesValid = false;
    }
}

$elapsed = microtime(true) - $startTime;

check(
    count($keys) === $iterations,
    'All 10,000 generated API keys are unique'
);

check(
    count($hashes) === $iterations,
    'All 10,000 generated hashes are unique'
);

check(
    $allKeysValid,
    'All generated API keys have a valid format'
);

check(
    $allHashesValid,
    'All generated hashes are correct'
);

check(
    $allPrefixesValid,
    'All generated prefixes are correct'
);

//--------------------------------------------------
// Display test summary
//--------------------------------------------------

echo "\n";
echo "==================================================\n";
echo "Test summary\n";
echo "==================================================\n";

echo "Passed:       {$passed}\n";
echo "Failed:       {$failed}\n";
echo "Total:        " . ($passed + $failed) . "\n";
echo "Keys tested:  {$iterations}\n";
echo "Elapsed time: " . number_format($elapsed, 4) . " seconds\n";

echo "==================================================\n\n";

exit($failed === 0 ? 0 : 1);
