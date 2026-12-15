<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/sql-parser.php';

//--------------------------------------------------
// SQL parser test cases
//--------------------------------------------------

$tests = [

    'Multiple statements' => [
        'sql' => "SELECT 1; SELECT 2;",
        'expected' => 2,
    ],

    'Semicolon inside string' => [
        'sql' => "SELECT 'Hello; World'; SELECT 2;",
        'expected' => 2,
    ],

    'Double quoted string' => [
        'sql' => 'SELECT "Hello; World"; SELECT 2;',
        'expected' => 2,
    ],

    'Escaped single quote' => [
        'sql' => "SELECT 'It\\'s working; yes'; SELECT 2;",
        'expected' => 2,
    ],

    'Doubled single quote' => [
        'sql' => "SELECT 'It''s working; yes'; SELECT 2;",
        'expected' => 2,
    ],

    'Backtick identifier' => [
        'sql' => "SELECT `column;name` FROM `table`; SELECT 2;",
        'expected' => 2,
    ],

    'Single-line comment' => [
        'sql' => "-- Comment; ignored\nSELECT 1;",
        'expected' => 1,
    ],

    'Hash comment' => [
        'sql' => "# Comment; ignored\nSELECT 1;",
        'expected' => 1,
    ],

    'Block comment' => [
        'sql' => "/* Comment; ignored */ SELECT 1;",
        'expected' => 1,
    ],

    'Empty statements' => [
        'sql' => ";;; SELECT 1; ;;",
        'expected' => 1,
    ],

    'Missing final semicolon' => [
        'sql' => "SELECT 1; SELECT 2",
        'expected' => 2,
    ],

    'Comments only' => [
        'sql' => "-- Comment\n/* Another comment */",
        'expected' => 0,
    ],

    'Unterminated string' => [
        'sql' => "SELECT 'Invalid;",
        'expected' => null,
    ],

    'Unterminated block comment' => [
        'sql' => "SELECT 1; /* Invalid",
        'expected' => null,
    ],

    'Unsupported DELIMITER' => [
        'sql' => "DELIMITER $$\nSELECT 1$$",
        'expected' => null,
    ],

    'Executable comment' => [
        'sql' => "/*!40101 SET SQL_MODE='' */;",
        'expected' => null,
    ],
];

//--------------------------------------------------
// Execute tests
//--------------------------------------------------

echo PHP_EOL;
echo "3DTilesNederland SQL Parser Tests\n";
echo "=================================\n\n";

$passed = 0;
$failed = 0;

foreach ($tests as $name => $test) {

    try {

        $statements = split_sql_statements(
            $test['sql']
        );

        $success =
            $test['expected'] !== null &&
            count($statements) === $test['expected'];

    } catch (RuntimeException $error) {

        $success = $test['expected'] === null;
    }

    if ($success) {

        echo "[OK] {$name}\n";
        $passed++;

    } else {

        echo "[FAILED] {$name}\n";
        $failed++;
    }
}

//--------------------------------------------------
// Display test summary
//--------------------------------------------------

echo PHP_EOL;
echo "Passed : {$passed}\n";
echo "Failed : {$failed}\n";
echo PHP_EOL;

exit($failed === 0 ? 0 : 1);