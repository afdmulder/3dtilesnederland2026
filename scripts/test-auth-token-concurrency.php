<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland Authentication Token Concurrency Tests
 *
 ************************************************************************/

if (PHP_SAPI !== 'cli') {
    exit(1);
}

putenv('MIGRATION_ENV=local');

require_once __DIR__ . '/../lib/RegistrationService.php';
require_once __DIR__ . '/../lib/EmailVerificationService.php';
require_once __DIR__ . '/../lib/ResendVerificationService.php';
require_once __DIR__ . '/../lib/PasswordResetService.php';
require_once __DIR__ . '/../lib/UserStatusService.php';



//--------------------------------------------------
// Configuration
//--------------------------------------------------

const TEST_DATABASE = 'u310942610_3dtiles_local';
const TEST_REQUESTS = 20;
const READY_TIMEOUT = 60;
const WORKER_TIMEOUT = 120;

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';


//--------------------------------------------------
// Protect non-local environments
//--------------------------------------------------

if (getenv('APP_ENV') !== 'local') {
    throw new RuntimeException('LOCAL only.');
}

$pdo = database_pdo();

if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== TEST_DATABASE) {
    throw new RuntimeException('Unexpected database. LOCAL only.');
}


//--------------------------------------------------
// Test helpers
//--------------------------------------------------

function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label . ': FAILED');
    }

    echo $label . ': OK' . PHP_EOL;
}


function scalar(PDO $pdo, string $sql, array $params): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}


function countAuditEvents(
    PDO $pdo,
    int $userId,
    string $eventType
): int {

    return (int)scalar(
        $pdo,
        'SELECT COUNT(*) FROM audit_log
         WHERE user_id = ? AND event_type = ?',
        [$userId, $eventType]
    );
}


function countValidTokens(
    PDO $pdo,
    int $userId,
    string $tokenType
): int {

    return (int)scalar(
        $pdo,
        'SELECT COUNT(*) FROM auth_tokens
         WHERE user_id = ?
           AND token_type = ?
           AND used_at IS NULL
           AND expires_at > UTC_TIMESTAMP()',
        [$userId, $tokenType]
    );
}


//--------------------------------------------------
// Worker process
//--------------------------------------------------

if (($argv[1] ?? '') === '--worker') {

    try {

        echo "READY\n";
        fflush(STDOUT);

        $input = fgets(STDIN);

        if ($input === false) {
            throw new RuntimeException('Missing worker input.');
        }

        $job = json_decode(
            $input,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        //--------------------------------------------------
        // Validate temporary test user
        //--------------------------------------------------

        $email = $job['email'] ?? '';

        if (!is_string($email) || !preg_match(
            '/^auth-concurrency-[a-f0-9]{32}@example\.invalid$/D',
            $email
        )) {
            throw new RuntimeException('Invalid test email.');
        }

        $userId = (int)($job['user_id'] ?? 0);

        $actualEmail = scalar(
            $pdo,
            'SELECT email FROM users WHERE id = ?',
            [$userId]
        );

        if ($actualEmail !== $email) {
            throw new RuntimeException('Test user mismatch.');
        }

        //--------------------------------------------------
        // Execute worker transaction
        //--------------------------------------------------

        $pdo->beginTransaction();

        switch ($job['action'] ?? '') {

            case 'verify':

                $token = $job['token'] ?? '';

                $owner = scalar(
                    $pdo,
                    'SELECT user_id FROM auth_tokens
                     WHERE token_hash = ?',
                    [hash('sha256', $token)]
                );

                if ((int)$owner !== $userId) {
                    throw new RuntimeException('Token owner mismatch.');
                }

                $success = EmailVerificationService::verify(
                    $pdo,
                    $token
                );

                break;

            case 'resend':

                $success = ResendVerificationService::resend(
                    $pdo,
                    $email
                ) !== null;

                break;

            case 'password_reset':

                $token = $job['token'] ?? '';

                $owner = scalar(
                    $pdo,
                    "SELECT user_id FROM auth_tokens
                     WHERE token_hash = ?
                       AND token_type = 'password_reset'",
                    [hash('sha256', $token)]
                );

                if ((int)$owner !== $userId) {
                    throw new RuntimeException(
                        'Reset token owner mismatch.'
                    );
                }

                $success = PasswordResetService::reset(
                    $pdo,
                    $token,
                    $job['password']
                );

                break;

            case 'password_reset_request':

                $success = PasswordResetService::request(
                    $pdo,
                    $email
                ) !== null;

                break;

            default:

                throw new RuntimeException('Unknown worker action.');
        }

        if ($success) {
            $pdo->commit();
        } else {
            $pdo->rollBack();
        }

        echo $success ? "SUCCESS\n" : "REJECTED\n";
        fflush(STDOUT);

        exit(0);

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        // Never expose credentials or raw tokens.

        fwrite(
            STDERR,
            'Worker failed: ' . get_class($e) . PHP_EOL
        );

        exit(1);
    }
}


//--------------------------------------------------
// Create committed temporary test user
//--------------------------------------------------

function createTestUser(PDO $pdo): array
{
    $email = 'auth-concurrency-'
        . bin2hex(random_bytes(16))
        . '@example.invalid';

    $pdo->beginTransaction();

    try {

        $registration = RegistrationService::register(
            $pdo,
            [
                'email' => $email,
                'password' => bin2hex(random_bytes(24)),
                'display_name' => 'Auth concurrency test'
            ]
        );

        $userId = (int)$registration['user_id'];

        $statement = $pdo->prepare(
            "SELECT a.id, a.uuid
             FROM accounts a
             JOIN account_members m ON m.account_id = a.id
             WHERE m.user_id = ?
               AND m.role = 'owner'
               AND a.account_type = 'personal'"
        );

        $statement->execute([$userId]);

        $accounts = $statement->fetchAll();

        if (count($accounts) !== 1) {
            throw new RuntimeException('Unexpected test account.');
        }

        $fixture = [
            'user_id' => $userId,
            'user_uuid' => $registration['user_uuid'],
            'account_id' => (int)$accounts[0]['id'],
            'account_uuid' => $accounts[0]['uuid'],
            'email' => $email,
            'token' => $registration['verification_token']
        ];

        $pdo->commit();

        return $fixture;

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}


//--------------------------------------------------
// Safely remove committed test records
//--------------------------------------------------

function cleanupTestUser(PDO $pdo, array $fixture): void
{
    $userId = $fixture['user_id'];
    $accountId = $fixture['account_id'];

    $pdo->beginTransaction();

    try {

        //--------------------------------------------------
        // Validate exact user and account ownership
        //--------------------------------------------------

        $statement = $pdo->prepare(
            'SELECT uuid, email FROM users
             WHERE id = ? FOR UPDATE'
        );

        $statement->execute([$userId]);

        $user = $statement->fetch();

        if (
            !$user ||
            $user['uuid'] !== $fixture['user_uuid'] ||
            $user['email'] !== $fixture['email'] ||
            !preg_match(
                '/^auth-concurrency-[a-f0-9]{32}@example\.invalid$/D',
                $user['email']
            )
        ) {
            throw new RuntimeException('Unsafe user cleanup.');
        }

        $statement = $pdo->prepare(
            'SELECT uuid, account_type FROM accounts
             WHERE id = ? FOR UPDATE'
        );

        $statement->execute([$accountId]);

        $account = $statement->fetch();

        if (
            !$account ||
            $account['uuid'] !== $fixture['account_uuid'] ||
            $account['account_type'] !== 'personal'
        ) {
            throw new RuntimeException('Unsafe account cleanup.');
        }

        $statement = $pdo->prepare(
            'SELECT user_id, account_id, role
             FROM account_members
             WHERE account_id = ? OR user_id = ?
             FOR UPDATE'
        );

        $statement->execute([$accountId, $userId]);

        $members = $statement->fetchAll();

        if (
            count($members) !== 1 ||
            (int)$members[0]['user_id'] !== $userId ||
            (int)$members[0]['account_id'] !== $accountId ||
            $members[0]['role'] !== 'owner'
        ) {
            throw new RuntimeException('Unexpected account membership.');
        }

        //--------------------------------------------------
        // Reject unexpected commercial dependencies
        //--------------------------------------------------

        $dependencies = [
            [
                'SELECT COUNT(*) FROM api_keys
                 WHERE account_id = ? OR created_by_user_id = ?',
                [$accountId, $userId]
            ],
            [
                'SELECT COUNT(*) FROM api_usage_daily
                 WHERE account_id = ?',
                [$accountId]
            ],
            [
                'SELECT COUNT(*) FROM stripe_webhook_events
                 WHERE account_id = ?',
                [$accountId]
            ]
        ];

        foreach ($dependencies as [$sql, $params]) {

            if ((int)scalar($pdo, $sql, $params) !== 0) {
                throw new RuntimeException(
                    'Unexpected commercial dependencies.'
                );
            }
        }

        //--------------------------------------------------
        // Delete only records belonging to this fixture
        //--------------------------------------------------

        $deletions = [
            [
                'DELETE FROM audit_log
                 WHERE user_id = ?
                    OR (entity_type = ? AND entity_uuid = ?)
                    OR (entity_type = ? AND entity_uuid = ?)',
                [
                    $userId,
                    'user',
                    $fixture['user_uuid'],
                    'account',
                    $fixture['account_uuid']
                ]
            ],
            [
                'DELETE FROM auth_tokens WHERE user_id = ?',
                [$userId]
            ],
            [
                'DELETE FROM user_identities WHERE user_id = ?',
                [$userId]
            ],
            [
                'DELETE FROM account_subscriptions WHERE account_id = ?',
                [$accountId]
            ],
            [
                'DELETE FROM account_members
                 WHERE account_id = ? AND user_id = ?',
                [$accountId, $userId]
            ],
            [
                'DELETE FROM accounts WHERE id = ? AND uuid = ?',
                [$accountId, $fixture['account_uuid']]
            ],
            [
                'DELETE FROM users WHERE id = ? AND uuid = ?',
                [$userId, $fixture['user_uuid']]
            ]
        ];

        $removed = 0;

        foreach ($deletions as [$sql, $params]) {

            $statement = $pdo->prepare($sql);
            $statement->execute($params);

            $removed += $statement->rowCount();
        }

        //--------------------------------------------------
        // Verify cleanup before commit
        //--------------------------------------------------

        $checks = [
            ['users', 'id', $userId],
            ['accounts', 'id', $accountId],
            ['auth_tokens', 'user_id', $userId],
            ['user_identities', 'user_id', $userId],
            ['account_members', 'user_id', $userId],
            ['account_members', 'account_id', $accountId],
            ['account_subscriptions', 'account_id', $accountId],
            ['audit_log', 'user_id', $userId]
        ];

        foreach ($checks as [$table, $column, $id]) {

            if ((int)scalar(
                $pdo,
                "SELECT COUNT(*) FROM $table WHERE $column = ?",
                [$id]
            ) !== 0) {
                throw new RuntimeException('Incomplete cleanup.');
            }
        }

        $pdo->commit();

        echo "Cleanup: OK ($removed records removed)\n";

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        fwrite(
            STDERR,
            "Cleanup failed for user $userId, account $accountId.\n"
        );

        throw $e;
    }
}


//--------------------------------------------------
// Execute independent concurrent workers
//--------------------------------------------------

function runWorkers(array $job): array
{
    $workers = [];

    $success = 0;
    $rejected = 0;
    $errors = 0;

    $successfulWorkers = [];

    try {

        //--------------------------------------------------
        // Start independent PHP processes
        //--------------------------------------------------

        for ($i = 1; $i <= TEST_REQUESTS; $i++) {

            $process = proc_open(
                [PHP_BINARY, __FILE__, '--worker'],
                [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w']
                ],
                $pipes
            );

            if (!is_resource($process)) {
                throw new RuntimeException('Unable to start worker.');
            }

            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $workers[$i] = [
                'process' => $process,
                'stdin' => $pipes[0],
                'stdout' => $pipes[1],
                'stderr' => $pipes[2],
                'output' => '',
                'error' => ''
            ];
        }

        //--------------------------------------------------
        // Wait until all workers are ready
        //--------------------------------------------------

        $deadline = microtime(true) + READY_TIMEOUT;

        do {

            $ready = 0;

            foreach ($workers as &$worker) {

                $worker['output'] .= stream_get_contents(
                    $worker['stdout']
                );

                $worker['error'] .= stream_get_contents(
                    $worker['stderr']
                );

                if ($worker['error'] !== '') {
                    throw new RuntimeException('Worker startup failed.');
                }

                if (trim($worker['output']) === 'READY') {
                    $ready++;
                }
            }

            unset($worker);

            if ($ready === TEST_REQUESTS) {
                break;
            }

            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Worker readiness timeout.');
            }

            usleep(10000);

        } while (true);

        echo "Workers ready: $ready/" . TEST_REQUESTS . PHP_EOL;

        //--------------------------------------------------
        // Release all workers
        //--------------------------------------------------

        foreach ($workers as $i => &$worker) {

        $workerJob = $job;

        //--------------------------------------------------
        // Support mixed concurrent worker actions
        //--------------------------------------------------

        if (isset($job['actions'])) {

            $actions = $job['actions'];

            $workerJob['action'] =
                $actions[($i - 1) % count($actions)];

            unset($workerJob['actions']);
        }

            //--------------------------------------------------
            // Assign a unique password to each reset worker
            //--------------------------------------------------

            if ($workerJob['action'] === 'password_reset') {

                $workerJob['password'] =
                    $job['password_prefix'] . '-' . $i;

                unset($workerJob['password_prefix']);
            }

            $payload = json_encode(
                $workerJob,
                JSON_THROW_ON_ERROR
            ) . PHP_EOL;

            $worker['output'] = '';

            if (fwrite($worker['stdin'], $payload) !== strlen($payload)) {
                throw new RuntimeException('Worker input failed.');
            }

            fflush($worker['stdin']);
            fclose($worker['stdin']);

            $worker['stdin'] = null;
        }

        unset($worker);

        //--------------------------------------------------
        // Collect results with a bounded timeout
        //--------------------------------------------------

        $deadline = microtime(true) + WORKER_TIMEOUT;

        while ($workers !== []) {

            foreach ($workers as $i => $worker) {

                $workers[$i]['output'] .= stream_get_contents(
                    $worker['stdout']
                );

                $workers[$i]['error'] .= stream_get_contents(
                    $worker['stderr']
                );

                $status = proc_get_status($worker['process']);

                if ($status['running']) {
                    continue;
                }

                $output = trim(
                    $workers[$i]['output']
                    . stream_get_contents($worker['stdout'])
                );

                $error = trim(
                    $workers[$i]['error']
                    . stream_get_contents($worker['stderr'])
                );

                fclose($worker['stdout']);
                fclose($worker['stderr']);

                $closeCode = proc_close($worker['process']);

                $exitCode = $status['exitcode'] >= 0
                    ? $status['exitcode']
                    : $closeCode;

                unset($workers[$i]);

                if ($exitCode !== 0 || $error !== '') {

                    $errors++;
                    printf("Worker %02d: ERROR\n", $i);

                } elseif ($output === 'SUCCESS') {

                    $success++;

                    $successfulWorkers[] = $i;

                    printf("Worker %02d: SUCCESS\n", $i);

                } elseif ($output === 'REJECTED') {

                    $rejected++;
                    printf("Worker %02d: REJECTED\n", $i);

                } else {

                    $errors++;
                    printf("Worker %02d: UNEXPECTED OUTPUT\n", $i);
                }
            }

            if ($workers !== [] && microtime(true) >= $deadline) {
                throw new RuntimeException('Worker execution timeout.');
            }

            usleep(10000);
        }

        echo PHP_EOL;
        echo "Successful: $success\n";
        echo "Rejected:   $rejected\n";
        echo "Errors:     $errors\n";

        return [
            'success' => $success,
            'rejected' => $rejected,
            'errors' => $errors,
            'successful_workers' => $successfulWorkers
        ];

    } finally {

        //--------------------------------------------------
        // Stop remaining workers before database cleanup
        //--------------------------------------------------

        foreach ($workers as $worker) {

            proc_terminate($worker['process'], 9);

            foreach (['stdin', 'stdout', 'stderr'] as $pipe) {

                if (is_resource($worker[$pipe])) {
                    fclose($worker[$pipe]);
                }
            }

            proc_close($worker['process']);
        }
    }
}


//--------------------------------------------------
// Scenario A - Concurrent email verification
//--------------------------------------------------

function testConcurrentVerification(PDO $pdo): void
{
    echo "\n========================================\n";
    echo "Scenario A - Concurrent verification\n";
    echo "========================================\n\n";

    $fixture = createTestUser($pdo);

    try {

        $userId = $fixture['user_id'];

        $result = runWorkers([
            'action' => 'verify',
            'user_id' => $userId,
            'email' => $fixture['email'],
            'token' => $fixture['token']
        ]);

        check(
            $result['success'] === 1,
            'Exactly one successful verification'
        );

        check(
            $result['rejected'] === TEST_REQUESTS - 1,
            'Remaining verifications rejected'
        );

        check(
            $result['errors'] === 0,
            'No worker errors'
        );

        check(
            scalar(
                $pdo,
                'SELECT status FROM users WHERE id = ?',
                [$userId]
            ) === 'active',
            'User activated'
        );

        check(
            (int)scalar(
                $pdo,
                'SELECT COUNT(*) FROM users
                 WHERE id = ? AND email_verified_at IS NOT NULL',
                [$userId]
            ) === 1,
            'Email verified'
        );

        check(
            (int)scalar(
                $pdo,
                "SELECT COUNT(*) FROM auth_tokens
                 WHERE user_id = ?
                   AND token_type = 'email_verification'
                   AND token_hash = ?
                   AND used_at IS NOT NULL",
                [$userId, hash('sha256', $fixture['token'])]
            ) === 1,
            'Original token consumed'
        );

        check(
            countValidTokens(
                $pdo,
                $userId,
                'email_verification'
            ) === 0,
            'No valid verification tokens remain'
        );

        check(
            countAuditEvents(
                $pdo,
                $userId,
                'user.email_verified'
            ) === 1,
            'Exactly one verification audit event'
        );

        echo "\nScenario A: OK\n";

    } finally {

        cleanupTestUser($pdo, $fixture);
    }
}


//--------------------------------------------------
// Scenario B - Concurrent verification token resend
//--------------------------------------------------

function testConcurrentResend(PDO $pdo): void
{
    echo "\n========================================\n";
    echo "Scenario B - Concurrent resend\n";
    echo "========================================\n\n";

    $fixture = createTestUser($pdo);

    try {

        $userId = $fixture['user_id'];

        //--------------------------------------------------
        // Move original token outside the cooldown window
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "UPDATE auth_tokens
             SET created_at = TIMESTAMPADD(
                 MINUTE, -2, UTC_TIMESTAMP()
             )
             WHERE user_id = ?
               AND token_hash = ?
               AND token_type = 'email_verification'"
        );

        $statement->execute([
            $userId,
            hash('sha256', $fixture['token'])
        ]);

        check(
            $statement->rowCount() === 1,
            'Original token outside cooldown window'
        );

        $result = runWorkers([
            'action' => 'resend',
            'user_id' => $userId,
            'email' => $fixture['email']
        ]);

        check(
            $result['success'] === 1,
            'Exactly one replacement issued'
        );

        check(
            $result['rejected'] === TEST_REQUESTS - 1,
            'Remaining resend requests rejected'
        );

        check(
            $result['errors'] === 0,
            'No worker errors'
        );

        check(
            countValidTokens(
                $pdo,
                $userId,
                'email_verification'
            ) === 1,
            'Exactly one valid verification token'
        );

        check(
            (int)scalar(
                $pdo,
                "SELECT COUNT(*) FROM auth_tokens
                 WHERE user_id = ?
                   AND token_type = 'email_verification'",
                [$userId]
            ) === 2,
            'Exactly two token history records'
        );

        check(
            (int)scalar(
                $pdo,
                'SELECT COUNT(*) FROM auth_tokens
                 WHERE user_id = ?
                   AND token_hash = ?
                   AND expires_at <= UTC_TIMESTAMP()
                   AND used_at IS NULL',
                [$userId, hash('sha256', $fixture['token'])]
            ) === 1,
            'Original token expired without consumption'
        );

        check(
            scalar(
                $pdo,
                'SELECT status FROM users WHERE id = ?',
                [$userId]
            ) === 'pending',
            'User remains pending'
        );

        check(
            countAuditEvents(
                $pdo,
                $userId,
                'user.verification_resent'
            ) === 1,
            'Exactly one resend audit event'
        );

        echo "\nScenario B: OK\n";

    } finally {

        cleanupTestUser($pdo, $fixture);
    }
}

//--------------------------------------------------
// Scenario C - Concurrent password reset
//--------------------------------------------------

function testConcurrentPasswordReset(PDO $pdo): void
{
    echo "\n========================================\n";
    echo "Scenario C - Concurrent password reset\n";
    echo "========================================\n\n";

    $fixture = createTestUser($pdo);

    try {

        $userId = $fixture['user_id'];

        //--------------------------------------------------
        // Activate temporary test user
        //--------------------------------------------------

        $pdo->beginTransaction();

        check(
            EmailVerificationService::verify(
                $pdo,
                $fixture['token']
            ),
            'Test user activated'
        );

        //--------------------------------------------------
        // Issue initial password reset token
        //--------------------------------------------------

        $reset = PasswordResetService::request(
            $pdo,
            $fixture['email']
        );

        check(
            $reset !== null,
            'Password reset token issued'
        );

        $pdo->commit();

        $token = $reset['reset_token'];

        //--------------------------------------------------
        // Capture original authentication state
        //--------------------------------------------------

        $originalVersion = (int)scalar(
            $pdo,
            'SELECT session_version FROM users WHERE id = ?',
            [$userId]
        );

        $originalHash = scalar(
            $pdo,
            'SELECT password_hash FROM users WHERE id = ?',
            [$userId]
        );

        //--------------------------------------------------
        // Execute concurrent password resets
        //--------------------------------------------------

        $passwordPrefix = bin2hex(random_bytes(24));

        $result = runWorkers([
            'action' => 'password_reset',
            'user_id' => $userId,
            'email' => $fixture['email'],
            'token' => $token,
            'password_prefix' => $passwordPrefix
        ]);

        //--------------------------------------------------
        // Validate worker results
        //--------------------------------------------------

        check(
            $result['success'] === 1,
            'Exactly one successful password reset'
        );

        check(
            $result['rejected'] === TEST_REQUESTS - 1,
            'Remaining password resets rejected'
        );

        check(
            $result['errors'] === 0,
            'No worker errors'
        );

        check(
            count($result['successful_workers']) === 1,
            'Exactly one successful worker identified'
        );

        $winner = $result['successful_workers'][0];

        //--------------------------------------------------
        // Validate password update
        //--------------------------------------------------

        $newHash = scalar(
            $pdo,
            'SELECT password_hash FROM users WHERE id = ?',
            [$userId]
        );

        check(
            is_string($newHash) &&
            $newHash !== $originalHash,
            'Password hash changed'
        );

        check(
            password_verify(
                $passwordPrefix . '-' . $winner,
                $newHash
            ),
            'Winning worker password stored'
        );

        //--------------------------------------------------
        // Verify all rejected passwords are invalid
        //--------------------------------------------------

        $rejectedPasswordsValid = 0;

        for ($i = 1; $i <= TEST_REQUESTS; $i++) {

            if ($i === $winner) {
                continue;
            }

            if (password_verify(
                $passwordPrefix . '-' . $i,
                $newHash
            )) {
                $rejectedPasswordsValid++;
            }
        }

        check(
            $rejectedPasswordsValid === 0,
            'All rejected worker passwords invalid'
        );

        //--------------------------------------------------
        // Validate session invalidation
        //--------------------------------------------------

        $newVersion = (int)scalar(
            $pdo,
            'SELECT session_version FROM users WHERE id = ?',
            [$userId]
        );

        check(
            $newVersion === $originalVersion + 1,
            'Session version incremented exactly once'
        );

        //--------------------------------------------------
        // Validate token consumption
        //--------------------------------------------------

        check(
            (int)scalar(
                $pdo,
                "SELECT COUNT(*) FROM auth_tokens
                 WHERE user_id = ?
                   AND token_type = 'password_reset'
                   AND token_hash = ?
                   AND used_at IS NOT NULL",
                [$userId, hash('sha256', $token)]
            ) === 1,
            'Original reset token consumed'
        );

        check(
            countValidTokens(
                $pdo,
                $userId,
                'password_reset'
            ) === 0,
            'No valid reset tokens remain'
        );

        //--------------------------------------------------
        // Validate user status
        //--------------------------------------------------

        check(
            scalar(
                $pdo,
                'SELECT status FROM users WHERE id = ?',
                [$userId]
            ) === 'active',
            'User remains active'
        );

        //--------------------------------------------------
        // Validate audit records
        //--------------------------------------------------

        check(
            countAuditEvents(
                $pdo,
                $userId,
                'auth.password_reset_requested'
            ) === 1,
            'Exactly one password reset request audit event'
        );

        check(
            countAuditEvents(
                $pdo,
                $userId,
                'auth.password_reset_completed'
            ) === 1,
            'Exactly one password reset completion audit event'
        );

        echo "\nScenario C: OK\n";

    } finally {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        cleanupTestUser($pdo, $fixture);
    }
}

//--------------------------------------------------
// Scenario D - Concurrent password reset request
//--------------------------------------------------

function testConcurrentPasswordResetRequest(PDO $pdo): void
{
    echo "\n========================================\n";
    echo "Scenario D - Concurrent password reset request\n";
    echo "========================================\n\n";

    $fixture = createTestUser($pdo);

    try {

        $userId = $fixture['user_id'];

        //--------------------------------------------------
        // Activate temporary test user
        //--------------------------------------------------

        $pdo->beginTransaction();

        check(
            EmailVerificationService::verify(
                $pdo,
                $fixture['token']
            ),
            'Test user activated'
        );

        //--------------------------------------------------
        // Issue initial password reset token
        //--------------------------------------------------

        $reset = PasswordResetService::request(
            $pdo,
            $fixture['email']
        );

        check(
            $reset !== null,
            'Initial password reset token issued'
        );

        $pdo->commit();

        $token = $reset['reset_token'];

        //--------------------------------------------------
        // Move original token outside cooldown window
        //--------------------------------------------------

        $statement = $pdo->prepare(
            "UPDATE auth_tokens
             SET created_at = TIMESTAMPADD(
                 MINUTE, -2, UTC_TIMESTAMP()
             )
             WHERE user_id = ?
               AND token_hash = ?
               AND token_type = 'password_reset'"
        );

        $statement->execute([
            $userId,
            hash('sha256', $token)
        ]);

        check(
            $statement->rowCount() === 1,
            'Original token outside cooldown window'
        );

        //--------------------------------------------------
        // Capture original authentication state
        //--------------------------------------------------

        $originalVersion = (int)scalar(
            $pdo,
            'SELECT session_version FROM users WHERE id = ?',
            [$userId]
        );

        $originalHash = scalar(
            $pdo,
            'SELECT password_hash FROM users WHERE id = ?',
            [$userId]
        );

        $originalAuditCount = countAuditEvents(
            $pdo,
            $userId,
            'auth.password_reset_requested'
        );

        //--------------------------------------------------
        // Execute concurrent password reset requests
        //--------------------------------------------------

        $result = runWorkers([
            'action' => 'password_reset_request',
            'user_id' => $userId,
            'email' => $fixture['email']
        ]);

        //--------------------------------------------------
        // Validate worker results
        //--------------------------------------------------

        check(
            $result['success'] === 1,
            'Exactly one replacement reset token issued'
        );

        check(
            $result['rejected'] === TEST_REQUESTS - 1,
            'Remaining reset requests rejected'
        );

        check(
            $result['errors'] === 0,
            'No worker errors'
        );

        //--------------------------------------------------
        // Validate token history
        //--------------------------------------------------

        check(
            countValidTokens(
                $pdo,
                $userId,
                'password_reset'
            ) === 1,
            'Exactly one valid password reset token'
        );

        check(
            (int)scalar(
                $pdo,
                "SELECT COUNT(*) FROM auth_tokens
                 WHERE user_id = ?
                   AND token_type = 'password_reset'",
                [$userId]
            ) === 2,
            'Exactly two reset token history records'
        );

        check(
            (int)scalar(
                $pdo,
                "SELECT COUNT(*) FROM auth_tokens
                 WHERE user_id = ?
                   AND token_type = 'password_reset'
                   AND token_hash = ?
                   AND expires_at <= UTC_TIMESTAMP()
                   AND used_at IS NULL",
                [$userId, hash('sha256', $token)]
            ) === 1,
            'Original reset token expired without consumption'
        );

        //--------------------------------------------------
        // Verify authentication state remains unchanged
        //--------------------------------------------------

        check(
            (int)scalar(
                $pdo,
                'SELECT session_version FROM users WHERE id = ?',
                [$userId]
            ) === $originalVersion,
            'Session version unchanged'
        );

        check(
            scalar(
                $pdo,
                'SELECT password_hash FROM users WHERE id = ?',
                [$userId]
            ) === $originalHash,
            'Password hash unchanged'
        );

        check(
            scalar(
                $pdo,
                'SELECT status FROM users WHERE id = ?',
                [$userId]
            ) === 'active',
            'User remains active'
        );

        //--------------------------------------------------
        // Validate audit records
        //--------------------------------------------------

        check(
            countAuditEvents(
                $pdo,
                $userId,
                'auth.password_reset_requested'
            ) === $originalAuditCount + 1,
            'Exactly one additional reset request audit event'
        );

        check(
            countAuditEvents(
                $pdo,
                $userId,
                'auth.password_reset_completed'
            ) === 0,
            'No password reset completion audit events'
        );

        echo "\nScenario D: OK\n";

    } finally {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        cleanupTestUser($pdo, $fixture);
    }
}

//--------------------------------------------------
// Scenario F - Password reset versus token replacement
//--------------------------------------------------

function testConcurrentResetAndReplacement(PDO $pdo): void
{
    echo "\n========================================\n";
    echo "Scenario F - Reset versus replacement\n";
    echo "========================================\n\n";

    $fixture = createTestUser($pdo);

    try {

        $userId = $fixture['user_id'];

        //--------------------------------------------------
        // Prepare active user and reset token
        //--------------------------------------------------

        $pdo->beginTransaction();

        check(
            EmailVerificationService::verify(
                $pdo,
                $fixture['token']
            ),
            'Test user activated'
        );

        $reset = PasswordResetService::request(
            $pdo,
            $fixture['email']
        );

        check(
            $reset !== null,
            'Initial reset token issued'
        );

        $pdo->commit();

        $token = $reset['reset_token'];

        $statement = $pdo->prepare(
            "UPDATE auth_tokens
             SET created_at = TIMESTAMPADD(
                 MINUTE, -2, UTC_TIMESTAMP()
             )
             WHERE user_id = ?
               AND token_hash = ?
               AND token_type = 'password_reset'"
        );

        $statement->execute([
            $userId,
            hash('sha256', $token)
        ]);

        check(
            $statement->rowCount() === 1,
            'Original token outside cooldown window'
        );

        //--------------------------------------------------
        // Capture original authentication state
        //--------------------------------------------------

        $originalVersion = (int)scalar(
            $pdo,
            'SELECT session_version FROM users WHERE id = ?',
            [$userId]
        );

        $originalHash = scalar(
            $pdo,
            'SELECT password_hash FROM users WHERE id = ?',
            [$userId]
        );

        //--------------------------------------------------
        // Execute mixed concurrent actions
        //--------------------------------------------------

        $passwordPrefix = bin2hex(random_bytes(24));

        $result = runWorkers([
            'actions' => [
                'password_reset',
                'password_reset_request'
            ],
            'user_id' => $userId,
            'email' => $fixture['email'],
            'token' => $token,
            'password_prefix' => $passwordPrefix
        ]);

        check(
            $result['errors'] === 0,
            'No worker errors'
        );

        //--------------------------------------------------
        // Identify successful actions
        //--------------------------------------------------

        $resetWinners = [];
        $requestWinners = [];

        foreach ($result['successful_workers'] as $worker) {

            if ($worker % 2 === 1) {

                $resetWinners[] = $worker;

            } else {

                $requestWinners[] = $worker;
            }
        }

        $resetCount = count($resetWinners);

        check(
            $resetCount <= 1,
            'At most one successful password reset'
        );

        check(
            count($requestWinners) === 1,
            'Exactly one replacement token issued'
        );

        check(
            $result['success'] === $resetCount + 1 &&
            $result['rejected'] ===
                TEST_REQUESTS - $result['success'],
            'Worker results consistent'
        );

        //--------------------------------------------------
        // Validate resulting authentication state
        //--------------------------------------------------

        $newVersion = (int)scalar(
            $pdo,
            'SELECT session_version FROM users WHERE id = ?',
            [$userId]
        );

        $newHash = scalar(
            $pdo,
            'SELECT password_hash FROM users WHERE id = ?',
            [$userId]
        );

        check(
            $newVersion === $originalVersion + $resetCount,
            'Session version consistent'
        );

        if ($resetCount === 1) {

            check(
                $newHash !== $originalHash &&
                password_verify(
                    $passwordPrefix . '-' . $resetWinners[0],
                    $newHash
                ),
                'Winning worker password stored'
            );

            echo "Outcome: Password reset first\n";

        } else {

            check(
                $newHash === $originalHash,
                'Original password preserved'
            );

            echo "Outcome: Token replacement first\n";
        }

        //--------------------------------------------------
        // Validate original token state
        //--------------------------------------------------

        $consumed = (int)scalar(
            $pdo,
            "SELECT COUNT(*) FROM auth_tokens
             WHERE user_id = ?
               AND token_hash = ?
               AND used_at IS NOT NULL",
            [$userId, hash('sha256', $token)]
        );

        check(
            $consumed === $resetCount,
            'Original token consumption consistent'
        );

        check(
            (int)scalar(
                $pdo,
                "SELECT COUNT(*) FROM auth_tokens
                 WHERE user_id = ?
                   AND token_hash = ?
                   AND used_at IS NULL
                   AND expires_at > UTC_TIMESTAMP()",
                [$userId, hash('sha256', $token)]
            ) === 0,
            'Original token no longer valid'
        );

        check(
            countValidTokens(
                $pdo,
                $userId,
                'password_reset'
            ) === 1,
            'Exactly one valid replacement token'
        );

        //--------------------------------------------------
        // Validate audit records
        //--------------------------------------------------

        check(
            countAuditEvents(
                $pdo,
                $userId,
                'auth.password_reset_completed'
            ) === $resetCount,
            'Password reset audit consistent'
        );

        check(
            countAuditEvents(
                $pdo,
                $userId,
                'auth.password_reset_requested'
            ) === 2,
            'Exactly two reset request audit events'
        );

        check(
            scalar(
                $pdo,
                'SELECT status FROM users WHERE id = ?',
                [$userId]
            ) === 'active',
            'User remains active'
        );

        echo "\nScenario F: OK\n";

    } finally {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        cleanupTestUser($pdo, $fixture);
    }
}

//--------------------------------------------------
// Scenarios H and I - Suspension token invalidation
// and transaction rollback
//--------------------------------------------------

function testSuspensionTokenInvalidation(PDO $pdo): void
{
    echo "\n========================================\n";
    echo "Scenarios H/I - Suspension token invalidation\n";
    echo "========================================\n\n";

    $fixture = createTestUser($pdo);

    try {

        $userId = $fixture['user_id'];

        //--------------------------------------------------
        // Prepare active user and valid reset token
        //--------------------------------------------------

        $pdo->beginTransaction();

        check(
            EmailVerificationService::verify(
                $pdo,
                $fixture['token']
            ),
            'Test user activated'
        );

        $reset = PasswordResetService::request(
            $pdo,
            $fixture['email']
        );

        check(
            $reset !== null,
            'Password reset token issued'
        );

        $pdo->commit();

        $token = $reset['reset_token'];

        $originalVersion = (int)scalar(
            $pdo,
            'SELECT session_version FROM users WHERE id = ?',
            [$userId]
        );

        $originalHash = scalar(
            $pdo,
            'SELECT password_hash FROM users WHERE id = ?',
            [$userId]
        );

        $originalExpiry = scalar(
            $pdo,
            'SELECT expires_at FROM auth_tokens
             WHERE user_id = ? AND token_hash = ?',
            [$userId, hash('sha256', $token)]
        );

        check(
            countValidTokens(
                $pdo,
                $userId,
                'password_reset'
            ) === 1,
            'Initial reset token valid'
        );

        //--------------------------------------------------
        // Scenario I - Verify transaction rollback
        //--------------------------------------------------

        echo "\nScenario I - Suspension rollback\n\n";

        $pdo->beginTransaction();

        check(
            UserStatusService::suspend($pdo, $userId),
            'User suspended within transaction'
        );

        check(
            countValidTokens(
                $pdo,
                $userId,
                'password_reset'
            ) === 0,
            'Reset token invalidated within transaction'
        );

        check(
            countAuditEvents(
                $pdo,
                $userId,
                'user.suspended'
            ) === 1,
            'Suspension audit created within transaction'
        );

        $pdo->rollBack();

        check(
            scalar(
                $pdo,
                'SELECT status FROM users WHERE id = ?',
                [$userId]
            ) === 'active',
            'Original user status restored'
        );

        check(
            (int)scalar(
                $pdo,
                'SELECT session_version FROM users WHERE id = ?',
                [$userId]
            ) === $originalVersion,
            'Original session version restored'
        );

        check(
            countValidTokens(
                $pdo,
                $userId,
                'password_reset'
            ) === 1,
            'Reset token validity restored'
        );

        check(
            scalar(
                $pdo,
                'SELECT expires_at FROM auth_tokens
                 WHERE user_id = ? AND token_hash = ?',
                [$userId, hash('sha256', $token)]
            ) === $originalExpiry,
            'Original token expiration restored'
        );

        check(
            countAuditEvents(
                $pdo,
                $userId,
                'user.suspended'
            ) === 0,
            'Suspension audit rolled back'
        );

        echo "\nScenario I: OK\n";

        //--------------------------------------------------
        // Scenario H - Permanent token invalidation
        //--------------------------------------------------

        echo "\nScenario H - Permanent token invalidation\n\n";

        $pdo->beginTransaction();

        check(
            UserStatusService::suspend($pdo, $userId),
            'User suspended'
        );

        $pdo->commit();

        check(
            countValidTokens(
                $pdo,
                $userId,
                'password_reset'
            ) === 0,
            'Outstanding reset token invalidated'
        );

        //--------------------------------------------------
        // Reject new reset requests during suspension
        //--------------------------------------------------

        $pdo->beginTransaction();

        check(
            PasswordResetService::request(
                $pdo,
                $fixture['email']
            ) === null,
            'Suspended user reset request rejected'
        );

        $pdo->rollBack();

        //--------------------------------------------------
        // Reactivate user
        //--------------------------------------------------

        $pdo->beginTransaction();

        check(
            UserStatusService::reactivate($pdo, $userId),
            'User reactivated'
        );

        $pdo->commit();

        //--------------------------------------------------
        // Reject previously invalidated reset token
        //--------------------------------------------------

        $pdo->beginTransaction();

        check(
            PasswordResetService::reset(
                $pdo,
                $token,
                bin2hex(random_bytes(24))
            ) === false,
            'Old reset token rejected after reactivation'
        );

        $pdo->rollBack();

        //--------------------------------------------------
        // Validate final authentication state
        //--------------------------------------------------

        check(
            scalar(
                $pdo,
                'SELECT status FROM users WHERE id = ?',
                [$userId]
            ) === 'active',
            'User remains active'
        );

        check(
            (int)scalar(
                $pdo,
                'SELECT session_version FROM users WHERE id = ?',
                [$userId]
            ) === $originalVersion + 1,
            'Session version permanently incremented'
        );

        check(
            scalar(
                $pdo,
                'SELECT password_hash FROM users WHERE id = ?',
                [$userId]
            ) === $originalHash,
            'Password hash unchanged'
        );

        check(
            countValidTokens(
                $pdo,
                $userId,
                'password_reset'
            ) === 0,
            'No valid reset tokens remain'
        );

        check(
            countAuditEvents(
                $pdo,
                $userId,
                'user.suspended'
            ) === 1,
            'Exactly one suspension audit event'
        );

        check(
            countAuditEvents(
                $pdo,
                $userId,
                'user.reactivated'
            ) === 1,
            'Exactly one reactivation audit event'
        );

        check(
            countAuditEvents(
                $pdo,
                $userId,
                'auth.password_reset_completed'
            ) === 0,
            'No unauthorized password reset completed'
        );

        echo "\nScenario H: OK\n";

    } finally {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        cleanupTestUser($pdo, $fixture);
    }
}

//--------------------------------------------------
// Execute test scenarios
//--------------------------------------------------

try {

    testConcurrentVerification($pdo);
    testConcurrentResend($pdo);
    testConcurrentPasswordReset($pdo);
    testConcurrentPasswordResetRequest($pdo);
    testConcurrentResetAndReplacement($pdo);
    testSuspensionTokenInvalidation($pdo);

    echo PHP_EOL;
    echo "Authentication token concurrency tests: OK\n";

    exit(0);

} catch (Throwable $e) {

    fwrite(
        STDERR,
        "\nAuthentication token concurrency tests: FAILED\n"
    );

    fwrite(
        STDERR,
        'Exception: ' . get_class($e) . PHP_EOL
    );

    if (!$e instanceof PDOException) {
        fwrite(STDERR, $e->getMessage() . PHP_EOL);
    }

    exit(1);
}
