<?php

declare(strict_types=1);

//--------------------------------------------------
// CLI only
//--------------------------------------------------

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI access only.');
}

//--------------------------------------------------
// Environment selection
//--------------------------------------------------

echo PHP_EOL;
echo "3DTilesNederland Database Migrations\n";
echo "===================================\n\n";

echo "1. LOCAL\n";
echo "2. TEST\n";
echo "3. PROD\n\n";

echo "Select environment: ";

$choice = trim((string) fgets(STDIN));

$environments = [
    '1' => 'local',
    '2' => 'test',
    '3' => 'prod',
];

if (!isset($environments[$choice])) {
    exit("Invalid environment.\n");
}

$environment = $environments[$choice];

putenv("MIGRATION_ENV={$environment}");

$_ENV['MIGRATION_ENV'] = $environment;
$_SERVER['MIGRATION_ENV'] = $environment;

//--------------------------------------------------
// Initialize
//--------------------------------------------------

$pdo = null;
$lockAcquired = false;
$lockName = null;
$exitCode = 0;

try {

    require_once __DIR__ . '/../config/database.php';

    require_once __DIR__ . '/lib/sql-parser.php';

    //--------------------------------------------------
    // Validate database connection
    //--------------------------------------------------

    $pdo = database_pdo();

    $expectedDatabase = match ($environment) {
        'local' => 'u310942610_3dtiles_local',
        'test'  => 'u310942610_3dtiles_test',
        'prod'  => 'u310942610_3dtiles_prod',
    };

    $actualDatabase = $pdo
        ->query('SELECT DATABASE()')
        ->fetchColumn();

    if ($actualDatabase !== $expectedDatabase) {
        throw new RuntimeException(
            'Database environment mismatch.'
        );
    }

    echo "\nEnvironment : {$environment}\n";
    echo "Database    : {$actualDatabase}\n";

    //--------------------------------------------------
    // Acquire shared database maintenance lock
    //--------------------------------------------------

    $lockName = '3dtiles:' . $actualDatabase . ':maintenance';

    $stmt = $pdo->prepare(
        'SELECT GET_LOCK(?, 0)'
    );

    $stmt->execute([$lockName]);

    $lockAcquired = (int) $stmt->fetchColumn() === 1;

    $stmt->closeCursor();

    if (!$lockAcquired) {
        throw new RuntimeException(
            'Another migration or seed process is running.'
        );
    }

    //--------------------------------------------------
    // Locate migration files
    //--------------------------------------------------

    $migrationDirectory =
        __DIR__ . '/../database/migrations';

    if (!is_dir($migrationDirectory)) {
        throw new RuntimeException(
            'Migration directory not found.'
        );
    }

    $files = glob($migrationDirectory . '/*.sql');

    if ($files === false) {
        throw new RuntimeException(
            'Unable to read migration directory.'
        );
    }

    sort($files, SORT_STRING);

    $migrations = [];

    foreach ($files as $file) {

        $version = basename($file);

        if (!preg_match(
            '/^\d{3}_[a-z0-9_]+\.sql$/',
            $version
        )) {
            throw new RuntimeException(
                "Invalid migration filename: {$version}"
            );
        }

        $sql = file_get_contents($file);

        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException(
                "Empty or unreadable migration: {$version}"
            );
        }

        // Parse and validate SQL before executing any migration.

        $statements = split_sql_statements($sql);

        if ($statements === []) {
            throw new RuntimeException(
                "No SQL statements found: {$version}"
            );
        }

        $migrations[$version] = [
            'statements' => $statements,
            'checksum'   => hash('sha256', $sql),
        ];
    }

    //--------------------------------------------------
    // Check migration history table
    //--------------------------------------------------

    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name = ?'
    );

    $stmt->execute(['schema_migrations']);

    $historyExists = (int) $stmt->fetchColumn() > 0;

    $stmt->closeCursor();

    $applied = [];

    if ($historyExists) {

        $rows = $pdo->query(
            'SELECT version, checksum, status,
                    started_at, applied_at
             FROM schema_migrations
             ORDER BY version'
        )->fetchAll();

        foreach ($rows as $row) {
            $applied[$row['version']] = $row;
        }
    }

    //--------------------------------------------------
    // Validate migration history
    //--------------------------------------------------

    foreach ($applied as $version => $row) {

        if ($row['status'] !== 'applied') {
            throw new RuntimeException(
                "Unresolved migration: {$version}. " .
                "Manual inspection required."
            );
        }

        if (!isset($migrations[$version])) {
            throw new RuntimeException(
                "Applied migration file missing: {$version}"
            );
        }

        if (!hash_equals(
            $row['checksum'],
            $migrations[$version]['checksum']
        )) {
            throw new RuntimeException(
                "Migration checksum mismatch: {$version}"
            );
        }
    }

    //--------------------------------------------------
    // Determine pending migrations
    //--------------------------------------------------

    $pending = array_diff_key(
        $migrations,
        $applied
    );

    // Prevent out-of-order migrations.

    if ($applied !== []) {

        $lastApplied = max(array_keys($applied));

        foreach ($pending as $version => $migration) {

            if (strcmp($version, $lastApplied) < 0) {
                throw new RuntimeException(
                    "Out-of-order migration: {$version}"
                );
            }
        }
    }

    //--------------------------------------------------
    // Display migration overview
    //--------------------------------------------------

    echo "\nApplied migrations\n";
    echo "------------------\n";

    if ($applied === []) {
        echo "None\n";
    }

    foreach ($applied as $version => $row) {
        echo "[OK] {$version}\n";
    }

    echo "\nPending migrations\n";
    echo "------------------\n";

    if ($pending === []) {
        echo "None\n";
    }

    foreach ($pending as $version => $migration) {
        echo "[PENDING] {$version}\n";
    }

    echo "\nApplied : " . count($applied) . "\n";
    echo "Pending : " . count($pending) . "\n";

    //--------------------------------------------------
    // Execute pending migrations
    //--------------------------------------------------

    if ($pending === []) {

        echo "\nDatabase is up to date.\n";

    } else {

        //--------------------------------------------------
        // Require explicit confirmation
        //--------------------------------------------------

        if ($environment === 'prod') {

            echo "\nWARNING: PRODUCTION DATABASE\n";
            echo "Type PRODUCTION to continue: ";

            $confirmed =
                trim((string) fgets(STDIN)) === 'PRODUCTION';

        } else {

            echo "\nExecute pending migrations? [y/N]: ";

            $confirmed =
                strtolower(trim((string) fgets(STDIN))) === 'y';
        }

        if (!$confirmed) {

            echo "\nMigration cancelled.\n";

        } else {

            //--------------------------------------------------
            // Initialize migration history
            //--------------------------------------------------

            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS schema_migrations (
                    version VARCHAR(255) NOT NULL,
                    checksum CHAR(64) NOT NULL,
                    status ENUM(
                        'running',
                        'applied',
                        'failed'
                    ) NOT NULL,
                    started_at DATETIME NOT NULL
                        DEFAULT CURRENT_TIMESTAMP,
                    applied_at DATETIME NULL,

                    PRIMARY KEY (version)
                ) ENGINE=InnoDB
                  DEFAULT CHARSET=utf8mb4
                  COLLATE=utf8mb4_unicode_ci"
            );

            //--------------------------------------------------
            // Prepare history statements
            //--------------------------------------------------

            $insert = $pdo->prepare(
                "INSERT INTO schema_migrations
                    (version, checksum, status)
                 VALUES (?, ?, 'running')"
            );

            $complete = $pdo->prepare(
                "UPDATE schema_migrations
                 SET status = 'applied',
                     applied_at = CURRENT_TIMESTAMP
                 WHERE version = ?
                   AND status = 'running'"
            );

            $fail = $pdo->prepare(
                "UPDATE schema_migrations
                 SET status = 'failed'
                 WHERE version = ?
                   AND status = 'running'"
            );

            //--------------------------------------------------
            // Execute migrations in order
            //--------------------------------------------------

            foreach ($pending as $version => $migration) {

                echo "\nApplying {$version}...\n";

                $insert->execute([
                    $version,
                    $migration['checksum'],
                ]);

                try {

                    //--------------------------------------------------
                    // Execute individual SQL statements
                    //--------------------------------------------------

                    $totalStatements = count(
                        $migration['statements']
                    );

                    foreach (
                        $migration['statements'] as $index => $sql
                    ) {

                        $statementNumber = $index + 1;

                        echo "  Executing statement ";
                        echo "{$statementNumber}/{$totalStatements}... ";

                        try {

                            $pdo->exec($sql);

                            echo "OK\n";

                        } catch (Throwable $statementError) {

                            echo "FAILED\n";

                            throw new RuntimeException(
                                "SQL statement {$statementNumber} " .
                                "of {$totalStatements} failed.\n" .
                                $statementError->getMessage(),
                                0,
                                $statementError
                            );
                        }
                    }

                    //--------------------------------------------------
                    // Register successful migration
                    //--------------------------------------------------

                    $complete->execute([$version]);

                    if ($complete->rowCount() !== 1) {
                        throw new RuntimeException(
                            'Unable to complete migration history.'
                        );
                    }

                    echo "[OK] {$version}\n";

                } catch (Throwable $migrationError) {

                    try {
                        $fail->execute([$version]);
                    } catch (Throwable $historyError) {
                        fwrite(
                            STDERR,
                            "Unable to update migration status.\n"
                        );
                    }

                    throw new RuntimeException(
                        "Migration failed: {$version}\n" .
                        "Partial database changes may exist.\n" .
                        "Manual inspection is required.\n" .
                        $migrationError->getMessage(),
                        0,
                        $migrationError
                    );
                }
            }

            echo "\nAll migrations completed successfully.\n";
        }
    }

} catch (Throwable $error) {

    fwrite(
        STDERR,
        "\nERROR: " . $error->getMessage() . "\n"
    );

    $exitCode = 1;

} finally {

    //--------------------------------------------------
    // Release maintenance lock
    //--------------------------------------------------

    if ($pdo !== null && $lockAcquired) {

        try {

            $stmt = $pdo->prepare(
                'SELECT RELEASE_LOCK(?)'
            );

            $stmt->execute([$lockName]);
            $stmt->closeCursor();

        } catch (Throwable $error) {

            fwrite(
                STDERR,
                "Unable to explicitly release database lock.\n"
            );

            $exitCode = 1;
        }
    }

    $pdo = null;
}

echo PHP_EOL;

exit($exitCode);