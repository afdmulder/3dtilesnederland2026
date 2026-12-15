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
echo "3DTilesNederland Database Seeds\n";
echo "===============================\n\n";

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
    fwrite(STDERR, "Invalid environment.\n");
    exit(1);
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
    // Validate required administration tables
    //--------------------------------------------------

    $stmt = $pdo->query(
        "SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN (
               'schema_migrations',
               'schema_seeds'
           )"
    );

    if ((int) $stmt->fetchColumn() !== 2) {
        throw new RuntimeException(
            'Required administration tables are missing. ' .
            'Run migrate.php first.'
        );
    }

    $stmt->closeCursor();

    //--------------------------------------------------
    // Validate migration history
    //--------------------------------------------------

    $stmt = $pdo->query(
        "SELECT version
         FROM schema_migrations
         WHERE status <> 'applied'"
    );

    $unresolved = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $stmt->closeCursor();

    if ($unresolved !== []) {
        throw new RuntimeException(
            'Unresolved migrations: ' .
            implode(', ', $unresolved)
        );
    }

    //--------------------------------------------------
    // Verify that all migrations have been applied
    //--------------------------------------------------

    $migrationFiles = glob(
        __DIR__ . '/../database/migrations/*.sql'
    );

    if ($migrationFiles === false) {
        throw new RuntimeException(
            'Unable to read migration directory.'
        );
    }

    $migrationHistory = $pdo->query(
        "SELECT version, checksum
         FROM schema_migrations
         WHERE status = 'applied'"
    )->fetchAll(PDO::FETCH_KEY_PAIR);

    foreach ($migrationFiles as $file) {

        $version = basename($file);
        $checksum = hash_file('sha256', $file);

        if (!isset($migrationHistory[$version])) {
            throw new RuntimeException(
                "Pending migration: {$version}. " .
                "Run migrate.php first."
            );
        }

        if (
            $checksum === false ||
            !hash_equals(
                $migrationHistory[$version],
                $checksum
            )
        ) {
            throw new RuntimeException(
                "Migration checksum mismatch: {$version}"
            );
        }

        unset($migrationHistory[$version]);
    }

    if ($migrationHistory !== []) {
        throw new RuntimeException(
            'Applied migration files are missing: ' .
            implode(', ', array_keys($migrationHistory))
        );
    }

    //--------------------------------------------------
    // Locate seed files
    //--------------------------------------------------

    $seedDirectory =
        __DIR__ . '/../database/seeds';

    if (!is_dir($seedDirectory)) {
        throw new RuntimeException(
            'Seed directory not found.'
        );
    }

    $files = glob($seedDirectory . '/*.sql');

    if ($files === false) {
        throw new RuntimeException(
            'Unable to read seed directory.'
        );
    }

    sort($files, SORT_STRING);

    $seeds = [];

    foreach ($files as $file) {

        $filename = basename($file);

        if (!preg_match(
            '/^\d{3}_[a-z0-9_]+\.sql$/',
            $filename
        )) {
            throw new RuntimeException(
                "Invalid seed filename: {$filename}"
            );
        }

        $sql = file_get_contents($file);

        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException(
                "Empty or unreadable seed: {$filename}"
            );
        }

        $statements = split_sql_statements($sql);

        if ($statements === []) {
            throw new RuntimeException(
                "No SQL statements found: {$filename}"
            );
        }

        //--------------------------------------------------
        // Restrict seeds to supported DML statements
        //--------------------------------------------------

        foreach ($statements as $index => $statement) {

            if (!preg_match(
                '/^(INSERT|UPDATE|DELETE)\b/i',
                $statement
            )) {

                $number = $index + 1;

                throw new RuntimeException(
                    "Unsupported SQL statement in {$filename}, " .
                    "statement {$number}. " .
                    "Only INSERT, UPDATE and DELETE are allowed."
                );
            }
        }

        $seeds[$filename] = [
            'statements' => $statements,
            'checksum'   => hash('sha256', $sql),
        ];
    }

    //--------------------------------------------------
    // Read seed history
    //--------------------------------------------------

    $rows = $pdo->query(
        'SELECT filename, checksum, applied_at
         FROM schema_seeds
         ORDER BY filename'
    )->fetchAll();

    $applied = [];

    foreach ($rows as $row) {
        $applied[$row['filename']] = $row;
    }

    //--------------------------------------------------
    // Validate seed history
    //--------------------------------------------------

    foreach ($applied as $filename => $row) {

        if (!isset($seeds[$filename])) {
            throw new RuntimeException(
                "Applied seed file missing: {$filename}"
            );
        }

        if (!hash_equals(
            $row['checksum'],
            $seeds[$filename]['checksum']
        )) {
            throw new RuntimeException(
                "Seed checksum mismatch: {$filename}"
            );
        }
    }

    //--------------------------------------------------
    // Determine pending seeds
    //--------------------------------------------------

    $pending = array_diff_key(
        $seeds,
        $applied
    );

    // Prevent out-of-order seeds.

    if ($applied !== []) {

        $lastApplied = max(array_keys($applied));

        foreach ($pending as $filename => $seed) {

            if (strcmp($filename, $lastApplied) < 0) {
                throw new RuntimeException(
                    "Out-of-order seed: {$filename}"
                );
            }
        }
    }

    //--------------------------------------------------
    // Display seed overview
    //--------------------------------------------------

    echo "\nApplied seeds\n";
    echo "-------------\n";

    if ($applied === []) {
        echo "None\n";
    }

    foreach ($applied as $filename => $row) {
        echo "[OK] {$filename}\n";
    }

    echo "\nPending seeds\n";
    echo "-------------\n";

    if ($pending === []) {
        echo "None\n";
    }

    foreach ($pending as $filename => $seed) {
        echo "[PENDING] {$filename}\n";
    }

    echo "\nApplied : " . count($applied) . "\n";
    echo "Pending : " . count($pending) . "\n";

    //--------------------------------------------------
    // Execute pending seeds
    //--------------------------------------------------

    if ($pending === []) {

        echo "\nDatabase seeds are up to date.\n";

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

            echo "\nExecute pending seeds? [y/N]: ";

            $confirmed =
                strtolower(trim((string) fgets(STDIN))) === 'y';
        }

        if (!$confirmed) {

            echo "\nSeeding cancelled.\n";

        } else {

            //--------------------------------------------------
            // Prepare seed history statement
            //--------------------------------------------------

            $insert = $pdo->prepare(
                'INSERT INTO schema_seeds
                    (filename, checksum)
                 VALUES (?, ?)'
            );

            //--------------------------------------------------
            // Execute seeds in order
            //--------------------------------------------------

            foreach ($pending as $filename => $seed) {

                echo "\nApplying {$filename}...\n";

                $pdo->beginTransaction();

                try {

                    $totalStatements = count(
                        $seed['statements']
                    );

                    foreach (
                        $seed['statements'] as $index => $sql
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
                    // Register successful seed
                    //--------------------------------------------------

                    $insert->execute([
                        $filename,
                        $seed['checksum'],
                    ]);

                    //--------------------------------------------------
                    // Commit seed and history together
                    //--------------------------------------------------

                    $pdo->commit();

                    echo "[OK] {$filename}\n";

                } catch (Throwable $seedError) {

                    if ($pdo->inTransaction()) {

                        $pdo->rollBack();

                        echo "Transaction rolled back.\n";
                    }

                    throw new RuntimeException(
                        "Seed failed: {$filename}\n" .
                        $seedError->getMessage(),
                        0,
                        $seedError
                    );
                }
            }

            echo "\nAll seeds completed successfully.\n";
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