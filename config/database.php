<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland Database Configuration
 *
 ************************************************************************/

require_once __DIR__ . '/bootstrap.php';


/************************************************************************
 *
 * Required environment variable
 *
 ************************************************************************/

function env_required(string $name): string {

    $value = getenv($name);

    if ($value === false || $value === '') {

        throw new RuntimeException(
            "Missing environment variable: {$name}"
        );
    }

    return $value;
}


/************************************************************************
 *
 * Database connection
 *
 ************************************************************************/

function database_pdo(): PDO {

    static $pdo = null;

    //--------------------------------------------------
    // Reuse existing connection
    //--------------------------------------------------

    if ($pdo instanceof PDO) {

        return $pdo;
    }


    //--------------------------------------------------
    // Database configuration
    //--------------------------------------------------

    $environment = env_required('APP_ENV');

    $host = env_required('DB_HOST');

    $port = getenv('DB_PORT') ?: '3306';

    $name = env_required('DB_NAME');

    $user = env_required('DB_USER');

    $pass = env_required('DB_PASSWORD');


    //--------------------------------------------------
    // Validate database identity
    //--------------------------------------------------

    $expectedDatabaseNames = [

        'local' => 'u310942610_3dtiles_local',

        'test'  => 'u310942610_3dtiles_test',

        'prod'  => 'u310942610_3dtiles_prod'

    ];

    if (
        !isset($expectedDatabaseNames[$environment]) ||
        $name !== $expectedDatabaseNames[$environment]
    ) {

        throw new RuntimeException(
            'Database identity mismatch.'
        );
    }


    //--------------------------------------------------
    // Validate connection parameters
    //--------------------------------------------------

    if (!preg_match('/^[a-zA-Z0-9.-]+$/', $host)) {

        throw new RuntimeException(
            'Invalid database hostname.'
        );
    }

    if (
        !ctype_digit($port) ||
        (int) $port < 1 ||
        (int) $port > 65535
    ) {

        throw new RuntimeException(
            'Invalid database port.'
        );
    }


    //--------------------------------------------------
    // PDO configuration
    //--------------------------------------------------

    $dsn =
        "mysql:host={$host};" .
        "port={$port};" .
        "dbname={$name};" .
        "charset=utf8mb4";

    $options = [

        PDO::ATTR_ERRMODE =>
            PDO::ERRMODE_EXCEPTION,

        PDO::ATTR_DEFAULT_FETCH_MODE =>
            PDO::FETCH_ASSOC,

        PDO::ATTR_EMULATE_PREPARES =>
            false,

        PDO::ATTR_PERSISTENT =>
            false,

        PDO::ATTR_TIMEOUT =>
            10,

        PDO::MYSQL_ATTR_LOCAL_INFILE =>
            false

    ];


    //--------------------------------------------------
    // Optional TLS configuration
    //--------------------------------------------------

    $sslCa = getenv('DB_SSL_CA') ?: '';

    if (
        !in_array($host, ['localhost', '127.0.0.1'], true)
        && $sslCa === ''
    ) {

        throw new RuntimeException(
            'TLS is required for remote database connections.'
        );
    }

    if ($sslCa !== '') {

        if (
            !is_file($sslCa) ||
            !is_readable($sslCa)
        ) {

            throw new RuntimeException(
                'Database CA certificate is unavailable.'
            );
        }

        $options[PDO::MYSQL_ATTR_SSL_CA] =
            $sslCa;

        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] =
            true;
    }


    //--------------------------------------------------
    // Connect
    //--------------------------------------------------

    $connection = new PDO(
        $dsn,
        $user,
        $pass,
        $options
    );


    //--------------------------------------------------
    // Verify actual connected database
    //--------------------------------------------------

    $actualDatabase = $connection
        ->query('SELECT DATABASE()')
        ->fetchColumn();

    if ($actualDatabase !== $name) {

        throw new RuntimeException(
            'Connected database identity mismatch.'
        );
    }


    //--------------------------------------------------
    // Verify TLS when configured
    //--------------------------------------------------

    if ($sslCa !== '') {

        $sslStatus = $connection
            ->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")
            ->fetch(PDO::FETCH_NUM);

        if (empty($sslStatus[1])) {

            throw new RuntimeException(
                'Database TLS connection is not active.'
            );
        }
    }


    //--------------------------------------------------
    // Enforce UTC for all database sessions
    //--------------------------------------------------

    $connection->exec(
        "SET SESSION time_zone = '+00:00'"
    );


    //--------------------------------------------------
    // Validate SQL mode compatibility
    //--------------------------------------------------

    $sqlMode = (string) $connection
        ->query("SELECT @@SESSION.sql_mode")
        ->fetchColumn();

    $sqlModes = array_map(
        'trim',
        explode(',', strtoupper($sqlMode))
    );

    foreach (
        ['ANSI_QUOTES', 'NO_BACKSLASH_ESCAPES']
        as $unsupportedMode
    ) {

        if (in_array($unsupportedMode, $sqlModes, true)) {

            throw new RuntimeException(
                'Unsupported SQL mode: ' . $unsupportedMode
            );
        }
    }


    //--------------------------------------------------
    // Ensure strict SQL mode
    //--------------------------------------------------

    if (
        !in_array('STRICT_TRANS_TABLES', $sqlModes, true)
        && !in_array('STRICT_ALL_TABLES', $sqlModes, true)
    ) {

        $sqlModes[] = 'STRICT_TRANS_TABLES';

        $connection->exec(
            "SET SESSION sql_mode = "
            . $connection->quote(
                implode(',', array_filter($sqlModes))
            )
        );
    }


    //--------------------------------------------------
    // Store validated connection
    //--------------------------------------------------

    $pdo = $connection;

    return $pdo;
}
