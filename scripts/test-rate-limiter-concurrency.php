<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/RateLimiter.php';

//--------------------------------------------------
// Configuration
//--------------------------------------------------

const TEST_REQUESTS = 20;
const TEST_LIMIT = 5;
const TEST_WINDOW = 60;
const TEST_DATABASE = 'u310942610_3dtiles_local';

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

$pdo = database_pdo();

//--------------------------------------------------
// Protect non-local environments
//--------------------------------------------------

$database = $pdo
    ->query('SELECT DATABASE()')
    ->fetchColumn();

if ($database !== TEST_DATABASE) {
    fwrite(STDERR, "Test requires LOCAL database.\n");
    exit(1);
}

//--------------------------------------------------
// Worker process
//--------------------------------------------------

if (($argv[1] ?? '') === '--worker') {

    $eventType = $argv[2] ?? '';
    $startAt = (float) ($argv[3] ?? 0);

    if (!preg_match(
        '/^test\.rate_limit\.[a-f0-9]{16}$/D',
        $eventType
    )) {
        exit(1);
    }

    while (microtime(true) < $startAt) {
        usleep(1000);
    }

    $allowed = RateLimiter::tryRegisterAttempt(
        $eventType,
        TEST_LIMIT,
        TEST_WINDOW,
        $pdo
    );

    echo $allowed ? "ALLOWED\n" : "BLOCKED\n";

    exit(0);
}

//--------------------------------------------------
// Initialize concurrency test
//--------------------------------------------------

$eventType = 'test.rate_limit.'
    . bin2hex(random_bytes(8));

$startAt = microtime(true) + 5;

$processes = [];

$allowed = 0;
$blocked = 0;
$errors = 0;
$passed = false;

try {

    //--------------------------------------------------
    // Start independent PHP processes
    //--------------------------------------------------

    for ($i = 1; $i <= TEST_REQUESTS; $i++) {

        $command = [
            PHP_BINARY,
            __FILE__,
            '--worker',
            $eventType,
            (string) $startAt
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ];

        $process = proc_open(
            $command,
            $descriptors,
            $pipes
        );

        if (!is_resource($process)) {
            throw new RuntimeException(
                'Unable to start worker.'
            );
        }

        fclose($pipes[0]);

        $processes[$i] = [
            'process' => $process,
            'stdout' => $pipes[1],
            'stderr' => $pipes[2]
        ];
    }

    echo "Started " . TEST_REQUESTS
        . " independent PHP processes.\n\n";

    //--------------------------------------------------
    // Collect worker results
    //--------------------------------------------------

    foreach ($processes as $i => $worker) {

        $output = trim(
            stream_get_contents($worker['stdout'])
        );

        $error = trim(
            stream_get_contents($worker['stderr'])
        );

        fclose($worker['stdout']);
        fclose($worker['stderr']);

        $exitCode = proc_close($worker['process']);

        unset($processes[$i]);

        if ($exitCode !== 0 || $error !== '') {

            $errors++;

            printf(
                "Worker %02d: ERROR %s\n",
                $i,
                $error
            );

        } elseif ($output === 'ALLOWED') {

            $allowed++;

            printf("Worker %02d: ALLOWED\n", $i);

        } elseif ($output === 'BLOCKED') {

            $blocked++;

            printf("Worker %02d: BLOCKED\n", $i);

        } else {

            $errors++;

            printf(
                "Worker %02d: UNEXPECTED OUTPUT\n",
                $i
            );
        }
    }

    //--------------------------------------------------
    // Verify database records
    //--------------------------------------------------

    $count = RateLimiter::countRecent(
        $eventType,
        '127.0.0.1',
        TEST_WINDOW,
        $pdo
    );

    echo "\n";
    echo "Allowed:             $allowed\n";
    echo "Blocked:             $blocked\n";
    echo "Errors:              $errors\n";
    echo "Registered attempts: $count\n";

    $passed =
        $allowed === TEST_LIMIT &&
        $blocked === TEST_REQUESTS - TEST_LIMIT &&
        $errors === 0 &&
        $count === TEST_LIMIT;

    echo $passed
        ? "\nConcurrency test: OK\n"
        : "\nConcurrency test: FAILED\n";

} finally {

    //--------------------------------------------------
    // Stop remaining worker processes
    //--------------------------------------------------

    foreach ($processes as $worker) {

        proc_terminate($worker['process']);

        fclose($worker['stdout']);
        fclose($worker['stderr']);

        proc_close($worker['process']);
    }

    //--------------------------------------------------
    // Remove temporary test records
    //--------------------------------------------------

    $stmt = $pdo->prepare(
        'DELETE FROM audit_log WHERE event_type = ?'
    );

    $stmt->execute([$eventType]);

    echo "Test records removed: "
        . $stmt->rowCount()
        . PHP_EOL;
}

exit($passed ? 0 : 1);