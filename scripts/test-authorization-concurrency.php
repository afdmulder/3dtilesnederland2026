<?php

declare(strict_types=1);

//--------------------------------------------------
// 3DTilesNederland Authorization Concurrency Tests
//--------------------------------------------------

if (PHP_SAPI !== 'cli') { exit(1); }
putenv('MIGRATION_ENV=local');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/Uuid.php';
require_once __DIR__ . '/../lib/AccountAuthorization.php';
require_once __DIR__ . '/../lib/SubscriptionService.php';
require_once __DIR__ . '/../lib/UserStatusService.php';

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$pdo = database_pdo();
if (getenv('APP_ENV') !== 'local' ||
    $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'u310942610_3dtiles_local') {
    throw new RuntimeException('LOCAL only.');
}
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 15');
$passed = 0;
function check(bool $ok, string $label): void {
    global $passed;
    if (!$ok) { throw new RuntimeException($label . ': FAILED'); }
    ++$passed;
    echo "[PASS] $label\n";
}
function scalar(PDO $pdo, string $sql, array $params): mixed {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchColumn();
}

//--------------------------------------------------
// Independent worker
//--------------------------------------------------

if (($argv[1] ?? '') === '--worker') {
    try {
        echo "READY\n"; fflush(STDOUT);
        $job = json_decode(fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $email = $job['email'];
        if (!preg_match('/^authorization-concurrency-[a-f0-9]{32}@example\.invalid$/D', $email) ||
            scalar($pdo, 'SELECT email FROM users WHERE id = ?', [$job['user_id']]) !== $email ||
            (int)scalar($pdo, "SELECT COUNT(*) FROM accounts a JOIN account_members m ON m.account_id=a.id WHERE a.id=? AND a.uuid=? AND a.account_type='personal' AND m.user_id=? AND m.role='owner'", [$job['account_id'], $job['account_uuid'], $job['user_id']]) !== 1) {
            throw new RuntimeException('Invalid fixture.');
        }
        $pdo->beginTransaction();
        echo "START\n"; fflush(STDOUT);
        try {
            SubscriptionService::requireApiAccess($pdo, (int)$job['account_id'], true);
            $pdo->commit();
            echo "SUCCESS\n";
        } catch (DomainException $e) {
            $pdo->rollBack();
            echo "REJECTED\n";
        }
        exit(0);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        fwrite(STDERR, 'Worker error: ' . get_class($e) . ' code=' . $e->getCode() . PHP_EOL);
        exit(1);
    }
}

//--------------------------------------------------
// Create committed isolated fixtures
//--------------------------------------------------

function createFixture(PDO $pdo): array {
    $f = ['email' => 'authorization-concurrency-' . bin2hex(random_bytes(16)) . '@example.invalid',
          'user_uuid' => Uuid::v4(), 'account_uuid' => Uuid::v4()];
    $pdo->beginTransaction();
    try {
        $plan = scalar($pdo, "SELECT id FROM subscription_plans WHERE code='DATA' AND active=1 AND api_access_enabled=1", []);
        if (!$plan) { throw new RuntimeException('DATA plan missing.'); }
        $pdo->prepare("INSERT INTO users (uuid,email,status,email_verified_at,session_version) VALUES (?,?,'active',UTC_TIMESTAMP(),1)")->execute([$f['user_uuid'],$f['email']]);
        $f['user_id'] = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO accounts (uuid,name,account_type,status) VALUES (?,'Authorization concurrency test','personal','active')")->execute([$f['account_uuid']]);
        $f['account_id'] = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO account_members (account_id,user_id,role) VALUES (?,?,'owner')")->execute([$f['account_id'],$f['user_id']]);
        $pdo->prepare("INSERT INTO account_subscriptions (account_id,subscription_plan_id,status,current_period_start,current_period_end) VALUES (?,?,'active',UTC_TIMESTAMP()-INTERVAL 1 DAY,UTC_TIMESTAMP()+INTERVAL 30 DAY)")->execute([$f['account_id'],$plan]);
        $pdo->commit();
        return $f;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}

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
                '/^authorization-concurrency-[a-f0-9]{32}@example\.invalid$/D',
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
// Run one worker while the parent holds its locks
//--------------------------------------------------

function readWorkerLine($pipe, int $seconds): ?string {
    stream_set_timeout($pipe, $seconds);
    $line = fgets($pipe);
    return $line === false ? null : trim($line);
}

function scenario(PDO $pdo, array $parent, array $child, string $mode): void {
    echo "\nScenario $mode\n";
    $process = proc_open([PHP_BINARY, __FILE__, '--worker'],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Worker startup failed.'); }
    try {
        check(readWorkerLine($pipes[1], 60) === 'READY', 'Worker ready');
        $pdo->beginTransaction();
        if (in_array($mode, ['C','D'], true)) {
            check(UserStatusService::suspend($pdo, $parent['user_id']), 'Owner suspended within transaction');
        } else {
            AccountAuthorization::requireOwner($pdo, $parent['user_id'], $parent['account_id'], true, '1');
            SubscriptionService::requireApiAccess($pdo, $parent['account_id'], true);
        }
        $payload = json_encode($child, JSON_THROW_ON_ERROR) . PHP_EOL;
        if (fwrite($pipes[0], $payload) !== strlen($payload)) { throw new RuntimeException('Worker input failed.'); }
        fflush($pipes[0]);
        check(readWorkerLine($pipes[1], 10) === 'START', 'Worker begins authorization');
        if ($mode === 'B') {
            check(readWorkerLine($pipes[1], 8) === 'SUCCESS', 'Different DATA account succeeds before parent releases locks');
            $pdo->rollBack();
        } else {
            $read = [$pipes[1]]; $write = null; $except = null;
            check(stream_select($read, $write, $except, 1) === 0, 'Worker has no result while parent holds locks');
            if ($mode === 'C') { $pdo->commit(); } else { $pdo->rollBack(); }
            check(readWorkerLine($pipes[1], 20) === ($mode === 'C' ? 'REJECTED' : 'SUCCESS'), 'Expected result after lock release');
        }
        $deadline = microtime(true) + 10;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) { break; }
            if (microtime(true) >= $deadline) { throw new RuntimeException('Worker exit timeout.'); }
            usleep(10000);
        } while (true);
        $error = stream_get_contents($pipes[2]);
        check($status['exitcode'] === 0 && $error === '', 'Worker exited without errors');
    } finally {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        proc_terminate($process, 9);
        foreach ($pipes as $pipe) { fclose($pipe); }
        proc_close($process);
    }
}

//--------------------------------------------------
// Execute scenarios and clean up committed fixtures
//--------------------------------------------------

$fixtures = [];
$failed = false;
try {
    $fixtures[] = createFixture($pdo);
    $fixtures[] = createFixture($pdo);
    [$a,$b] = $fixtures;
    scenario($pdo,$a,$a,'A');
    scenario($pdo,$a,$b,'B');
    scenario($pdo,$a,$a,'D');
    check(scalar($pdo,'SELECT status FROM users WHERE id=?',[$a['user_id']]) === 'active','Rollback restores active status');
    scenario($pdo,$a,$a,'C');
    check(scalar($pdo,'SELECT status FROM users WHERE id=?',[$a['user_id']]) === 'suspended','Committed suspension persists');
} catch (Throwable $e) {
    $failed = true;
    fwrite(STDERR, 'Test failed: ' . get_class($e) . ($e instanceof PDOException ? ' code=' . $e->getCode() : ': ' . $e->getMessage()) . PHP_EOL);
} finally {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    foreach ($fixtures as $fixture) {
        try { cleanupTestUser($pdo,$fixture); }
        catch (Throwable $e) { $failed = true; fwrite(STDERR,"Cleanup failed; inspect fixture IDs above.\n"); }
    }
}
echo "\nPassed: $passed\nResult: " . ($failed ? 'FAILED' : 'OK') . PHP_EOL;
exit($failed ? 1 : 0);
