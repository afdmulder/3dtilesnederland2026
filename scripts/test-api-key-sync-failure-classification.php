<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland API Key Synchronization Failure Classification Tests
 *
 ************************************************************************/

require_once __DIR__ . '/../lib/CloudflareKvService.php';
require_once __DIR__ . '/../lib/ApiKeySyncService.php';


//--------------------------------------------------
// Restrict execution to CLI
//--------------------------------------------------

if (PHP_SAPI !== 'cli') {
    exit(1);
}

ini_set('zend.exception_ignore_args', '1');


//--------------------------------------------------
// Initialize test environment
//--------------------------------------------------

$passed = 0;
$failed = 0;

$method = new ReflectionMethod(
    ApiKeySyncService::class,
    'classifySyncFailure'
);


//--------------------------------------------------
// Test helper
//--------------------------------------------------

function testClassification(
    ReflectionMethod $method,
    string $description,
    Throwable $exception,
    string $expectedAction,
    string $expectedMessage
): void {

    global $passed, $failed;

    try {

        $result = $method->invoke(null, $exception);

        $expected = [
            'action'  => $expectedAction,
            'message' => $expectedMessage
        ];

        if ($result !== $expected) {

            $failed++;

            echo "[FAIL] {$description}\n";

            echo 'Expected: ' .
                json_encode($expected) . "\n";

            echo 'Actual:   ' .
                json_encode($result) . "\n";

            return;
        }

        $passed++;

        echo "[PASS] {$description}\n";

    } catch (Throwable $exception) {

        $failed++;

        echo "[FAIL] {$description}\n";

        echo 'Unexpected exception: ' .
            get_class($exception) . "\n";
    }
}


//--------------------------------------------------
// Retryable HTTP failures
//--------------------------------------------------

echo "\n=== Retryable HTTP failures ===\n\n";

foreach ([408, 429, 500, 502, 503, 599] as $status) {

    testClassification(
        $method,
        "Retry HTTP {$status}",
        new CloudflareKvHttpException(
            'Synthetic HTTP failure.',
            $status
        ),
        'retry',
        'Cloudflare HTTP error: ' . $status
    );
}


//--------------------------------------------------
// Permanent HTTP failures
//--------------------------------------------------

echo "\n=== Permanent HTTP failures ===\n\n";

foreach ([0, 199, 300, 400, 401, 403, 404, 422] as $status) {

    testClassification(
        $method,
        "Fail HTTP {$status}",
        new CloudflareKvHttpException(
            'Synthetic HTTP failure.',
            $status
        ),
        'failed',
        'Cloudflare HTTP error: ' . $status
    );
}


//--------------------------------------------------
// Retryable transport failures
//--------------------------------------------------

echo "\n=== Retryable transport failures ===\n\n";

$retryableTransportErrors = [

    CURLE_COULDNT_RESOLVE_PROXY,
    CURLE_COULDNT_RESOLVE_HOST,
    CURLE_COULDNT_CONNECT,
    CURLE_OPERATION_TIMEDOUT,
    CURLE_GOT_NOTHING,
    CURLE_SEND_ERROR,
    CURLE_RECV_ERROR

];

foreach ($retryableTransportErrors as $errorCode) {

    testClassification(
        $method,
        "Retry transport error {$errorCode}",
        new CloudflareKvTransportException(
            'Synthetic transport failure.',
            $errorCode
        ),
        'retry',
        'Cloudflare transport error: ' . $errorCode
    );
}


//--------------------------------------------------
// Permanent transport failures
//--------------------------------------------------

echo "\n=== Permanent transport failures ===\n\n";

$permanentTransportErrors = [

    CURLE_UNSUPPORTED_PROTOCOL,
    CURLE_URL_MALFORMAT,
    60, // CURLE_PEER_FAILED_VERIFICATION
    CURLE_SSL_CERTPROBLEM

];

foreach ($permanentTransportErrors as $errorCode) {

    testClassification(
        $method,
        "Fail transport error {$errorCode}",
        new CloudflareKvTransportException(
            'Synthetic transport failure.',
            $errorCode
        ),
        'failed',
        'Cloudflare transport error: ' . $errorCode
    );
}


//--------------------------------------------------
// Invalid synchronization configuration
//--------------------------------------------------

echo "\n=== Invalid configuration ===\n\n";

foreach (
    [
        new InvalidArgumentException('Invalid argument.'),
        new DomainException('Invalid domain state.')
    ] as $exception
) {

    testClassification(
        $method,
        'Fail ' . get_class($exception),
        $exception,
        'failed',
        'Invalid synchronization configuration.'
    );
}


//--------------------------------------------------
// Database failures
//--------------------------------------------------

echo "\n=== Database failures ===\n\n";

foreach (
    [
        new PDOException('Database connection lost.'),
        new PDOException('Database operation failed.', 500)
    ] as $index => $exception
) {

    testClassification(
        $method,
        'Abort database failure ' . ($index + 1),
        $exception,
        'abort',
        'Database operation failed.'
    );
}


//--------------------------------------------------
// Unexpected failures
//--------------------------------------------------

echo "\n=== Unexpected failures ===\n\n";

foreach (
    [
        new RuntimeException('Unexpected failure.', 503),
        new LogicException('Synchronization lock lost.'),
        new TypeError('Invalid argument type.'),
        new Error('Unexpected programming error.')
    ] as $exception
) {

    testClassification(
        $method,
        'Abort ' . get_class($exception),
        $exception,
        'abort',
        'Unexpected synchronization failure.'
    );
}


//--------------------------------------------------
// Confidential error message protection
//--------------------------------------------------

echo "\n=== Confidential error message protection ===\n\n";

$secret = 'SYNTHETIC_SECRET_MUST_NOT_BE_EXPOSED';

$securityCases = [

    [
        new CloudflareKvHttpException($secret, 401),
        'failed',
        'Cloudflare HTTP error: 401'
    ],

    [
        new CloudflareKvTransportException(
            $secret,
            CURLE_OPERATION_TIMEDOUT
        ),
        'retry',
        'Cloudflare transport error: ' .
            CURLE_OPERATION_TIMEDOUT
    ],

    [
        new InvalidArgumentException($secret),
        'failed',
        'Invalid synchronization configuration.'
    ],

    [
        new PDOException($secret),
        'abort',
        'Database operation failed.'
    ],

    [
        new RuntimeException($secret),
        'abort',
        'Unexpected synchronization failure.'
    ]

];

foreach ($securityCases as $index => $case) {

    testClassification(
        $method,
        'Protect confidential message ' . ($index + 1),
        $case[0],
        $case[1],
        $case[2]
    );
}


//--------------------------------------------------
// Test summary
//--------------------------------------------------

echo "\n";

echo "Passed: {$passed}\n";
echo "Failed: {$failed}\n";

echo 'Result: ' .
    ($failed === 0 && $passed === 38 ? 'OK' : 'FAILED') .
    "\n";

exit($failed === 0 && $passed === 38 ? 0 : 1);