<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/OriginValidator.php';

$passed = 0;
$failed = 0;


//--------------------------------------------------
// Register test result
//--------------------------------------------------

function check(
    bool $condition,
    string $label
): void {

    global $passed, $failed;

    if ($condition) {

        $passed++;
        echo "[PASS] {$label}\n";

    } else {

        $failed++;
        echo "[FAIL] {$label}\n";
    }
}


//--------------------------------------------------
// Valid origins and normalization
//--------------------------------------------------

echo "\n=== Valid origins and normalization ===\n\n";

$validOrigins = [

    // Public HTTPS origins
    ['https://example.com', 'https://example.com'],
    ['https://3dcitytour.nl', 'https://3dcitytour.nl'],
    ['https://test.3dcitytour.nl', 'https://test.3dcitytour.nl'],
    ['https://sandcastle.cesium.com', 'https://sandcastle.cesium.com'],
    ['https://www.example.com', 'https://www.example.com'],
    ['https://my-app.example.com', 'https://my-app.example.com'],

    // Case normalization
    ['HTTPS://EXAMPLE.COM', 'https://example.com'],
    ['https://Example.COM', 'https://example.com'],

    // Whitespace and trailing slash
    [' https://example.com ', 'https://example.com'],
    ['https://example.com/', 'https://example.com'],

    // HTTPS ports
    ['https://example.com:443', 'https://example.com'],
    ['https://example.com:8443', 'https://example.com:8443'],
    ['https://example.com:00443', 'https://example.com'],
    ['https://example.com:80', 'https://example.com:80'],
    ['https://example.com:1', 'https://example.com:1'],
    ['https://example.com:65535', 'https://example.com:65535'],

    // Localhost
    ['http://localhost', 'http://localhost'],
    ['http://localhost:80', 'http://localhost'],
    ['http://localhost:5173', 'http://localhost:5173'],
    ['http://localhost:8080', 'http://localhost:8080'],
    ['http://localhost:3000', 'http://localhost:3000'],
    ['http://LOCALHOST:5173/', 'http://localhost:5173'],
    ['https://localhost:443', 'https://localhost'],
    ['https://localhost:8443', 'https://localhost:8443'],

    // IPv4 loopback
    ['http://127.0.0.1', 'http://127.0.0.1'],
    ['http://127.0.0.1:8080', 'http://127.0.0.1:8080'],
    ['https://127.0.0.1:443', 'https://127.0.0.1'],

    // IPv6 loopback
    ['http://[::1]', 'http://[::1]'],
    ['http://[::1]:5173', 'http://[::1]:5173'],
    ['http://[::1]:80', 'http://[::1]'],
    ['https://[::1]:443', 'https://[::1]'],

    // International domains in ASCII form
    ['https://xn--bcher-kva.de', 'https://xn--bcher-kva.de'],
];

foreach ($validOrigins as [$input, $expected]) {

    try {

        $normalized = OriginValidator::normalize($input);

        check(
            $normalized === $expected,
            "Normalize {$input}"
        );

        check(
            OriginValidator::isValid($input),
            "Accept {$input}"
        );

        check(
            OriginValidator::normalize($normalized) === $normalized,
            "Idempotent normalization {$input}"
        );

    } catch (Throwable $exception) {

        check(false, "Normalize {$input}");
        check(false, "Accept {$input}");
        check(false, "Idempotent normalization {$input}");
    }
}


//--------------------------------------------------
// Invalid origins
//--------------------------------------------------

echo "\n=== Invalid origins ===\n\n";

$invalidOrigins = [

    // Empty and special values
    '',
    ' ',
    '*',
    'null',

    // Missing or unsupported scheme
    'example.com',
    '//example.com',
    'ftp://example.com',
    'file://localhost',
    'javascript:alert(1)',
    'ws://example.com',
    'wss://example.com',

    // Insecure public origins
    'http://example.com',
    'http://3dcitytour.nl',
    'http://localhost.example.com',
    'http://localhost.evil.com',
    'http://192.168.1.10',

    // Wildcards
    'https://*.example.com',
    'https://example.*',
    'http://localhost:*',

    // Paths, queries and fragments
    'https://example.com/viewer',
    'https://example.com//',
    'https://example.com?test=1',
    'https://example.com?',
    'https://example.com#fragment',
    'https://example.com#',

    // User information
    'https://user@example.com',
    'https://user:password@example.com',
    'https://localhost@evil.com',

    // Invalid hostnames
    'https://',
    'https://example',
    'https://.example.com',
    'https://example..com',
    'https://-example.com',
    'https://example-.com',
    'https://my_app.example.com',
    'https://example.com.',
    'https://example.123',

    // Invalid ports
    'https://example.com:',
    'https://example.com:0',
    'https://example.com:65536',
    'https://example.com:99999',
    'https://example.com:123456',
    'https://example.com:-1',
    'https://example.com:+443',
    'https://example.com:abc',
    'https://example.com:443:80',

    // Unsupported IP addresses
    'https://192.168.1.10',
    'https://8.8.8.8',
    'http://127.0.0.2',
    'http://127.1',
    'http://2130706433',
    'http://0x7f000001',
    'http://[::2]',
    'http://::1',
    'https://[2001:db8::1]',

    // Encoding and malformed input
    'https://bücher.de',
    'https://%65xample.com',
    'https://example.com%2F',
    'https://example.com\\viewer',
    'https://exa mple.com',
    "https://example.com\n",
    "https://example.com\r",
    "https://example.com\t",
    "https://example.com\0",
    "\thttps://example.com",

    // Length restrictions
    'https://' . str_repeat('a', 64) . '.com',
    'https://' . str_repeat('a.', 130) . 'com',
    'https://' . str_repeat('a', 513) . '.com',
];

foreach ($invalidOrigins as $input) {

    $label = json_encode(
        $input,
        JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
    );

    $rejected = false;

    try {

        OriginValidator::normalize($input);

    } catch (InvalidArgumentException $exception) {

        $rejected = true;
    }

    check(
        $rejected,
        "Reject {$label}"
    );

    check(
        !OriginValidator::isValid($input),
        "Invalid {$label}"
    );
}


//--------------------------------------------------
// Development origin presets
//--------------------------------------------------

echo "\n=== Development origin presets ===\n\n";

$presets = OriginValidator::getPresets();

$expectedPresets = [
    'cesium_sandcastle' => 'https://sandcastle.cesium.com',
    '3dcitytour' => 'https://3dcitytour.nl',
    'localhost' => 'http://localhost',
    'localhost_vite' => 'http://localhost:5173',
    'localhost_8080' => 'http://localhost:8080',
    'localhost_3000' => 'http://localhost:3000',
];

check(
    count($presets) === count($expectedPresets),
    'Expected number of presets'
);

check(
    array_column($presets, 'code') === array_keys($expectedPresets),
    'Preset order: 3DCityTour immediately after Cesium Sandcastle'
);

$codes = [];
$origins = [];

foreach ($presets as $preset) {

    $code = $preset['code'] ?? '';
    $name = $preset['name'] ?? '';
    $origin = $preset['origin'] ?? '';

    check(
        is_string($code)
        && $code !== ''
        && is_string($name)
        && $name !== ''
        && is_string($origin)
        && $origin !== '',
        "Preset structure {$code}"
    );

    check(
        isset($expectedPresets[$code])
        && $expectedPresets[$code] === $origin,
        "Preset value {$code}"
    );

    check(
        OriginValidator::isValid($origin),
        "Preset validity {$code}"
    );

    check(
        OriginValidator::isValid($origin)
        && OriginValidator::normalize($origin) === $origin,
        "Preset canonical origin {$code}"
    );

    $codes[] = $code;
    $origins[] = $origin;
}

check(
    count(array_unique($codes)) === count($codes),
    'Unique preset codes'
);

check(
    count(array_unique($origins)) === count($origins),
    'Unique preset origins'
);


//--------------------------------------------------
// Test summary
//--------------------------------------------------

echo "\n========================================\n";
echo "OriginValidator test results\n";
echo "========================================\n";
echo "Passed : {$passed}\n";
echo "Failed : {$failed}\n";
echo "Total  : " . ($passed + $failed) . "\n";
echo "========================================\n\n";

exit($failed === 0 ? 0 : 1);