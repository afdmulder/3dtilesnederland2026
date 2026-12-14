<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland Database Connection Test
 *
 ************************************************************************/

if (PHP_SAPI !== 'cli') {

    http_response_code(403);
    exit('CLI execution only.');
}


/************************************************************************
 *
 * Select local environment
 *
 ************************************************************************/

putenv('MIGRATION_ENV=local');

$_ENV['MIGRATION_ENV'] = 'local';
$_SERVER['MIGRATION_ENV'] = 'local';


/************************************************************************
 *
 * Test database connection
 *
 ************************************************************************/

echo PHP_EOL;
echo "3DTilesNederland Database Connection Test" . PHP_EOL;
echo "========================================" . PHP_EOL;
echo PHP_EOL;

try {

    require_once __DIR__ . '/../config/database.php';

    //--------------------------------------------------
    // Display configuration
    //--------------------------------------------------

    echo "Environment : " . env_required('APP_ENV') . PHP_EOL;
    echo "Host        : " . env_required('DB_HOST') . PHP_EOL;
    echo "Database    : " . env_required('DB_NAME') . PHP_EOL;
    echo "User        : " . env_required('DB_USER') . PHP_EOL;

    echo PHP_EOL;
    echo "Connecting..." . PHP_EOL;

    $pdo = database_pdo();

    //--------------------------------------------------
    // Database information
    //--------------------------------------------------

    $info = $pdo->query("
        SELECT
            DATABASE() AS database_name,
            VERSION() AS database_version,
            @@character_set_database AS charset,
            @@collation_database AS collation
    ")->fetch();

    //--------------------------------------------------
    // TLS status
    //--------------------------------------------------

    $ssl = $pdo
        ->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")
        ->fetch(PDO::FETCH_NUM);

    $sslCipher = $ssl[1] ?? '';

    //--------------------------------------------------
    // Existing tables
    //--------------------------------------------------

    $tables = $pdo
        ->query('SHOW TABLES')
        ->fetchAll(PDO::FETCH_COLUMN);

    //--------------------------------------------------
    // Display results
    //--------------------------------------------------

    echo PHP_EOL;
    echo "Connection successful!" . PHP_EOL;
    echo PHP_EOL;

    echo "Database    : {$info['database_name']}" . PHP_EOL;
    echo "Version     : {$info['database_version']}" . PHP_EOL;
    echo "Charset     : {$info['charset']}" . PHP_EOL;
    echo "Collation   : {$info['collation']}" . PHP_EOL;

    echo "TLS         : " .
        ($sslCipher !== '' ? 'ACTIVE' : 'NOT ACTIVE') .
        PHP_EOL;

    echo "Cipher      : " .
        ($sslCipher !== '' ? $sslCipher : '-') .
        PHP_EOL;

    echo "Tables      : " . count($tables) . PHP_EOL;

    foreach ($tables as $table) {

        echo "  - {$table}" . PHP_EOL;
    }

    echo PHP_EOL;
    echo "Database connection test completed." . PHP_EOL;
    echo PHP_EOL;

    exit(0);

} catch (Throwable $e) {

    fwrite(
        STDERR,
        PHP_EOL .
        "DATABASE CONNECTION FAILED" . PHP_EOL .
        $e->getMessage() . PHP_EOL
    );

    exit(1);
}
