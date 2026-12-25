<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland Environment Loader
 *
 ************************************************************************/

$isCli = PHP_SAPI === 'cli';

$isDevelopmentServer = PHP_SAPI === 'cli-server';


/************************************************************************
 *
 * Select environment
 *
 ************************************************************************/

if ($isCli) {

    //--------------------------------------------------
    // CLI migrations, seeds and automated tests
    //--------------------------------------------------

    $migrationEnvironment = strtolower(
        trim(getenv('MIGRATION_ENV') ?: '')
    );

    $environment = $migrationEnvironment !== ''
        ? $migrationEnvironment
        : 'local';

} elseif ($isDevelopmentServer) {

    //--------------------------------------------------
    // Development server is restricted to LOCAL
    //--------------------------------------------------

    $environment = 'local';

} else {

    //--------------------------------------------------
    // Deployment environment from trusted server configuration
    //--------------------------------------------------

    $environment = getenv('DEPLOYMENT_ENV', true);

    if (!in_array($environment, ['test', 'prod'], true)) {

        throw new RuntimeException(
            'Invalid or missing deployment environment.'
        );
    }
}


/************************************************************************
 *
 * Validate selected environment
 *
 ************************************************************************/

if (!in_array($environment, ['local', 'test', 'prod'], true)) {

    throw new RuntimeException(
        'Invalid application environment.'
    );
}


/************************************************************************
 *
 * Validate HTTP hostname
 *
 ************************************************************************/

if (!$isCli) {

    $host = strtolower(
        trim($_SERVER['HTTP_HOST'] ?? '')
    );

    //--------------------------------------------------
    // Remove port number from hostname
    //--------------------------------------------------

    $host = preg_replace('/:\d+$/', '', $host);

    //--------------------------------------------------
    // Allowed hostnames per environment
    //--------------------------------------------------

    $allowedHosts = [

        'local' => [
            'localhost',
            '127.0.0.1'
        ],

        'test' => [
            'test.3dtilesnederland.nl',
            'www.test.3dtilesnederland.nl'
        ],

        'prod' => [
            '3dtilesnederland.nl',
            'www.3dtilesnederland.nl'
        ]

    ];

    if (!in_array($host, $allowedHosts[$environment], true)) {

        throw new RuntimeException(
            'Application hostname mismatch.'
        );
    }
}

/************************************************************************
 *
 * Select environment file
 *
 ************************************************************************/

switch ($environment) {

    case 'local':

        $envFile = dirname(__DIR__) . '/.env';
        break;

    case 'test':

        $envFile =
            '/home/u310942610/private/3dtilesnederland.nl/test/.env.test';

        break;

    case 'prod':

        $envFile =
            '/home/u310942610/private/3dtilesnederland/.env.prod';

        break;

    default:

        throw new RuntimeException(
            'Invalid application environment.'
        );
}


/************************************************************************
 *
 * Read environment file
 *
 ************************************************************************/

if (!is_file($envFile) || !is_readable($envFile)) {

    throw new RuntimeException(
        'Environment file missing or unreadable.'
    );
}

$lines = file(
    $envFile,
    FILE_IGNORE_NEW_LINES |
    FILE_SKIP_EMPTY_LINES
);

if ($lines === false) {

    throw new RuntimeException(
        'Unable to read environment file.'
    );
}


/************************************************************************
 *
 * Parse environment variables
 *
 ************************************************************************/

$variables = [];

foreach ($lines as $line) {

    $line = trim($line);

    //--------------------------------------------------
    // Skip empty lines and comments
    //--------------------------------------------------

    if (
        $line === '' ||
        str_starts_with($line, '#')
    ) {

        continue;
    }

    //--------------------------------------------------
    // Validate configuration line
    //--------------------------------------------------

    if (!str_contains($line, '=')) {

        throw new RuntimeException(
            'Invalid environment configuration line.'
        );
    }

    [$name, $value] = explode('=', $line, 2);

    $name = trim($name);
    $value = trim($value);

    if (!preg_match('/^[A-Z_][A-Z0-9_]*$/', $name)) {

        throw new RuntimeException(
            'Invalid environment variable name.'
        );
    }

    if (array_key_exists($name, $variables)) {

        throw new RuntimeException(
            "Duplicate environment variable: {$name}"
        );
    }

    //--------------------------------------------------
    // Remove surrounding quotes
    //--------------------------------------------------

    if (
        strlen($value) >= 2 &&
        (
            (
                str_starts_with($value, '"') &&
                str_ends_with($value, '"')
            ) ||
            (
                str_starts_with($value, "'") &&
                str_ends_with($value, "'")
            )
        )
    ) {

        $value = substr($value, 1, -1);
    }

    $variables[$name] = $value;
}


/************************************************************************
 *
 * Validate application identity
 *
 ************************************************************************/

if (
    ($variables['APP_NAME'] ?? '') !==
    '3DTilesNederland'
) {

    throw new RuntimeException(
        'Application identity mismatch.'
    );
}


/************************************************************************
 *
 * Validate environment identity
 *
 ************************************************************************/

if (
    ($variables['APP_ENV'] ?? '') !==
    $environment
) {

    throw new RuntimeException(
        'Application environment mismatch.'
    );
}


/************************************************************************
 *
 * Validate database identity
 *
 ************************************************************************/

$expectedDatabaseNames = [

    'local' => 'u310942610_3dtiles_local',

    'test'  => 'u310942610_3dtiles_test',

    'prod'  => 'u310942610_3dtiles_prod'

];

if (
    ($variables['DB_NAME'] ?? '') !==
    $expectedDatabaseNames[$environment]
) {

    throw new RuntimeException(
        'Database identity mismatch.'
    );
}


/************************************************************************
 *
 * Publish environment variables
 *
 ************************************************************************/

foreach ($variables as $name => $value) {

    if (!putenv("{$name}={$value}")) {

        throw new RuntimeException(
            "Unable to set environment variable: {$name}"
        );
    }

    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
}
