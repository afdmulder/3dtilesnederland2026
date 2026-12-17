<?php

declare(strict_types=1);

//--------------------------------------------------
// 3DTilesNederland API Key Concurrency Tests - Fixture Validation
//--------------------------------------------------

if (PHP_SAPI !== 'cli') { exit(1); }
putenv('MIGRATION_ENV=local');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/Uuid.php';
require_once __DIR__ . '/../lib/AccountAuthorization.php';
require_once __DIR__ . '/../lib/SubscriptionService.php';
require_once __DIR__ . '/../lib/ApiKeyService.php';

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
// Independent quota worker
//--------------------------------------------------

if (($argv[1] ?? '') === '--worker') {
    try {
        echo "READY\n"; fflush(STDOUT);
        $f = json_decode(fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
        if (!preg_match('/^api-key-concurrency-[a-f0-9]{32}@example\.invalid$/D', $f['email']) ||
            (int)scalar($pdo, "SELECT COUNT(*) FROM users u JOIN account_members m ON m.user_id=u.id JOIN accounts a ON a.id=m.account_id WHERE u.id=? AND u.uuid=? AND u.email=? AND a.id=? AND a.uuid=? AND a.account_type='personal' AND m.role='owner'", [$f['user_id'], $f['user_uuid'], $f['email'], $f['account_id'], $f['account_uuid']]) !== 1) {
            throw new RuntimeException('Invalid fixture.');
        }
        $pdo->beginTransaction();
        echo "START\n"; fflush(STDOUT);
        try {
            $operation = $f['operation'] ?? 'create';
            $result = runMutation($pdo, $f, $operation);
            unset($result);
            $pdo->commit();
            echo "SUCCESS\n";
        } catch (DomainException $e) {
            $pdo->rollBack();
            if ($operation === 'create' && $e->getMessage() === 'API key quota exceeded.') {
                echo "QUOTA_EXCEEDED\n";
            } elseif ($operation === 'reactivate' && $e->getMessage() === 'Revoked API keys cannot be reactivated or deactivated.') {
                echo "REVOKED\n";
            } else { throw $e; }
        }
        exit(0);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        fwrite(STDERR, 'Worker error: ' . get_class($e) . ' code=' . $e->getCode() . PHP_EOL);
        exit(1);
    }
}

function readWorkerLine($pipe, int $seconds): ?string {
    stream_set_timeout($pipe, $seconds);
    $line = fgets($pipe);
    return $line === false ? null : trim($line);
}

function testLastSlot(PDO $pdo, array $f, int $limit): void {
    $process = proc_open([PHP_BINARY, __FILE__, '--worker'],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Worker startup failed.'); }
    try {
        check(readWorkerLine($pipes[1], 60) === 'READY', 'Quota worker ready');
        $pdo->beginTransaction();
        $result = ApiKeyService::create($pdo, $f['user_id'], $f['account_id'], '1', 'Concurrent parent key');
        unset($result);
        check((int)scalar($pdo, 'SELECT COUNT(*) FROM api_keys WHERE account_id=?', [$f['account_id']]) === $limit, 'Parent fills last slot before commit');
        $payload = json_encode($f, JSON_THROW_ON_ERROR) . PHP_EOL;
        if (fwrite($pipes[0], $payload) !== strlen($payload)) { throw new RuntimeException('Worker input failed.'); }
        fflush($pipes[0]);
        check(readWorkerLine($pipes[1], 10) === 'START', 'Quota worker starts transaction');
        $read = [$pipes[1]]; $write = null; $except = null;
        check(stream_select($read, $write, $except, 1) === 0, 'Worker has no result while parent holds locks');
        $pdo->commit();
        check(readWorkerLine($pipes[1], 20) === 'QUOTA_EXCEEDED', 'Worker rejected specifically by quota after commit');
        $deadline = microtime(true) + 10;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) { break; }
            if (microtime(true) >= $deadline) { throw new RuntimeException('Worker exit timeout.'); }
            usleep(10000);
        } while (true);
        check($status['exitcode'] === 0 && stream_get_contents($pipes[2]) === '', 'Worker exited without errors');
    } finally {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        proc_terminate($process, 9);
        foreach ($pipes as $pipe) { fclose($pipe); }
        proc_close($process);
    }
    check((int)scalar($pdo, 'SELECT COUNT(*) FROM api_keys WHERE account_id=?', [$f['account_id']]) === $limit, 'Final key count equals quota');
    check((int)scalar($pdo, "SELECT COUNT(*) FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.account_id=?", [$f['account_id']]) === $limit, 'Exactly one additional queue record');
    check((int)scalar($pdo, "SELECT COUNT(*) FROM audit_log WHERE user_id=? AND event_type='api_key.created'", [$f['user_id']]) === $limit, 'Exactly one additional creation audit');
}

//--------------------------------------------------
// Verify independent account mutations and rollback
//--------------------------------------------------

function testIndependentAccounts(PDO $pdo, array $a, array $b, int $limit): void {
    $uuid = scalar($pdo, "SELECT uuid FROM api_keys WHERE account_id=? AND status='active' ORDER BY id LIMIT 1", [$a['account_id']]);
    $before = ApiKeyService::getByUuid($pdo, $a['user_id'], $a['account_id'], '1', $uuid);
    $process = proc_open([PHP_BINARY, __FILE__, '--worker'],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Worker startup failed.'); }
    try {
        check(readWorkerLine($pipes[1], 60) === 'READY', 'Independent worker ready');
        $pdo->beginTransaction();
        $revoked = ApiKeyService::revoke($pdo, $a['user_id'], $a['account_id'], '1', $uuid);
        check($revoked['status'] === 'revoked' && $revoked['sync_version'] === $before['sync_version'] + 1, 'Account A revoked key within open transaction');
        $payload = json_encode($b, JSON_THROW_ON_ERROR) . PHP_EOL;
        if (fwrite($pipes[0], $payload) !== strlen($payload)) { throw new RuntimeException('Worker input failed.'); }
        fflush($pipes[0]);
        check(readWorkerLine($pipes[1], 10) === 'START', 'Independent worker starts transaction');
        check(readWorkerLine($pipes[1], 8) === 'SUCCESS', 'Account B commits before account A releases locks');
        $deadline = microtime(true) + 10;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) { break; }
            if (microtime(true) >= $deadline) { throw new RuntimeException('Worker exit timeout.'); }
            usleep(10000);
        } while (true);
        check($status['exitcode'] === 0 && stream_get_contents($pipes[2]) === '', 'Independent worker exited without errors');
        $pdo->rollBack();
    } finally {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        proc_terminate($process, 9);
        foreach ($pipes as $pipe) { fclose($pipe); }
        proc_close($process);
    }
    check(ApiKeyService::getByUuid($pdo, $a['user_id'], $a['account_id'], '1', $uuid) === $before, 'Account A key restored after rollback');
    check((int)scalar($pdo, 'SELECT COUNT(*) FROM api_keys WHERE account_id=?', [$a['account_id']]) === $limit, 'Account A key count unchanged');
    check((int)scalar($pdo, 'SELECT COUNT(*) FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.account_id=?', [$a['account_id']]) === $limit, 'Account A queue restored');
    check((int)scalar($pdo, 'SELECT COUNT(*) FROM audit_log WHERE user_id=?', [$a['user_id']]) === $limit, 'Account A audit restored');
    check((int)scalar($pdo, "SELECT COUNT(*) FROM api_keys WHERE account_id=? AND status='active' AND sync_version=1 AND synced_version=0", [$b['account_id']]) === 1, 'Account B committed key preserved');
    check((int)scalar($pdo, "SELECT COUNT(*) FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.account_id=? AND q.sync_version=1 AND q.status='pending'", [$b['account_id']]) === 1, 'Account B pending queue preserved');
    check((int)scalar($pdo, "SELECT COUNT(*) FROM audit_log l JOIN api_keys k ON k.uuid=l.entity_uuid WHERE k.account_id=? AND l.user_id=? AND l.entity_type='api_key' AND l.event_type='api_key.created'", [$b['account_id'], $b['user_id']]) === 1, 'Account B creation audit preserved');
}

//--------------------------------------------------
// Concurrent mutations within one account
//--------------------------------------------------

function runMutation(PDO $pdo, array $f, string $operation): array {
    $args = [$pdo, $f['user_id'], $f['account_id'], '1'];
    if ($operation === 'create') {
        return ApiKeyService::create(...array_merge($args, ['Concurrent worker key']));
    }
    $uuid = $f['key_uuid'];
    if ((int)scalar($pdo, 'SELECT COUNT(*) FROM api_keys WHERE account_id=? AND uuid=? AND created_by_user_id=?', [$f['account_id'], $uuid, $f['user_id']]) !== 1) {
        throw new RuntimeException('Invalid fixture key.');
    }
    $args[] = $uuid;
    return match ($operation) {
        'deactivate' => ApiKeyService::deactivate(...$args),
        'reactivate' => ApiKeyService::reactivate(...$args),
        'revoke' => ApiKeyService::revoke(...$args),
        'update' => ApiKeyService::update(...array_merge($args, [$f['name'], $f['description'], $f['expires_at']])),
        default => throw new RuntimeException('Unknown operation.')
    };
}

function mutationCounts(PDO $pdo, array $f): array {
    return [
        (int)scalar($pdo, 'SELECT COUNT(*) FROM api_keys WHERE account_id=?', [$f['account_id']]),
        (int)scalar($pdo, "SELECT COUNT(*) FROM api_keys WHERE account_id=? AND status IN ('active','inactive')", [$f['account_id']]),
        (int)scalar($pdo, 'SELECT COUNT(*) FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.account_id=?', [$f['account_id']]),
        (int)scalar($pdo, 'SELECT COUNT(*) FROM audit_log WHERE user_id=?', [$f['user_id']])
    ];
}

//--------------------------------------------------
// Snapshot fixture queue and audit rows for rollback verification
//--------------------------------------------------

function fixtureQueueSnapshot(PDO $pdo, array $f): array {
    $stmt = $pdo->prepare('SELECT q.* FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.account_id=? ORDER BY q.id');
    $stmt->execute([$f['account_id']]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function fixtureAuditSnapshot(PDO $pdo, array $f): array {
    $stmt = $pdo->prepare('SELECT * FROM audit_log WHERE user_id=? ORDER BY id');
    $stmt->execute([$f['user_id']]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function testMutationRace(PDO $pdo, array $f, string $mode, int $limit): void {
    $uuid = scalar($pdo, "SELECT uuid FROM api_keys WHERE account_id=? AND status='active' ORDER BY id LIMIT 1", [$f['account_id']]);
    if (!is_string($uuid)) { throw new RuntimeException('Missing active fixture key.'); }
    $before = ApiKeyService::getByUuid($pdo, $f['user_id'], $f['account_id'], '1', $uuid);
    $counts = mutationCounts($pdo, $f);
    $parent = $child = $f;
    $parent['key_uuid'] = $child['key_uuid'] = $uuid;
    [$opA, $opB, $expected, $delta, $status] = match ($mode) {
        'C' => ['deactivate','deactivate','SUCCESS',1,'inactive'],
        'D' => ['revoke','reactivate','REVOKED',1,'revoked'],
        'E' => ['update','update','SUCCESS',2,'active'],
        'F' => ['revoke','create','SUCCESS',1,'revoked'],
        'G' => ['revoke','create','QUOTA_EXCEEDED',0,$before['status']]
    };
    // Use distinct future UTC expiration values, preserving other metadata.
    if ($mode === 'E') {
        foreach (['name','description'] as $field) { $parent[$field] = $child[$field] = $before[$field]; }
        $parent['expires_at'] = gmdate('Y-m-d H:i:s', time()+86400*7);
        $child['expires_at'] = gmdate('Y-m-d H:i:s', time()+86400*8);
    }
    if ($mode === 'G') {
        check($counts[1] === $limit, 'G quota full before rollback race');
        $queueBefore = fixtureQueueSnapshot($pdo, $f);
        $auditBefore = fixtureAuditSnapshot($pdo, $f);
    }
    $child['operation'] = $opB;
    $process = proc_open([PHP_BINARY, __FILE__, '--worker'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Worker startup failed.'); }
    try {
        check(readWorkerLine($pipes[1],60)==='READY', "$mode worker ready");
        $pdo->beginTransaction();
        $result = runMutation($pdo,$parent,$opA);
        check($result['sync_version']===$before['sync_version']+1, "$mode parent mutation increments version");
        $payload=json_encode($child,JSON_THROW_ON_ERROR).PHP_EOL;
        if (fwrite($pipes[0],$payload)!==strlen($payload)) { throw new RuntimeException('Worker input failed.'); }
        fflush($pipes[0]);
        check(readWorkerLine($pipes[1],10)==='START', "$mode worker starts transaction");
        $read=[$pipes[1]]; $write=null; $except=null;
        check(stream_select($read,$write,$except,1)===0, "$mode worker has no result before transaction release");
        if ($mode === 'G') { $pdo->rollBack(); } else { $pdo->commit(); }
        check(readWorkerLine($pipes[1],20)===$expected, "$mode expected worker result");
        $deadline=microtime(true)+10;
        do {
            $state=proc_get_status($process);
            if (!$state['running']) { break; }
            if (microtime(true)>=$deadline) { throw new RuntimeException('Worker exit timeout.'); }
            usleep(10000);
        } while (true);
        check($state['exitcode']===0 && stream_get_contents($pipes[2])==='', "$mode worker exited without errors");
    } finally {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        proc_terminate($process,9);
        foreach ($pipes as $pipe) { fclose($pipe); }
        proc_close($process);
    }
    $after=ApiKeyService::getByUuid($pdo,$f['user_id'],$f['account_id'],'1',$uuid);
    check($after['status']===$status && $after['sync_version']===$before['sync_version']+$delta && $after['synced_version']===$before['synced_version'], "$mode final key status and versions");
    if ($mode === 'G') {
        check($after === $before, 'G complete key metadata restored');
        check(mutationCounts($pdo,$f) === $counts, 'G account counts unchanged');
        check(fixtureQueueSnapshot($pdo,$f) === $queueBefore, 'G queue restored exactly');
        check(fixtureAuditSnapshot($pdo,$f) === $auditBefore, 'G audit restored exactly');
        return;
    }
    $extra=$mode==='F'?1:0;
    $released=$mode==='D'?1:0;
    check(mutationCounts($pdo,$f)===[$counts[0]+$extra,$counts[1]-$released,$counts[2]+$delta+$extra,$counts[3]+$delta+$extra], "$mode exact key queue and audit counts");
    check((int)scalar($pdo,"SELECT COUNT(*) FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.account_id=? AND k.uuid=? AND q.sync_version>? AND q.sync_version<=? AND q.status='pending'",[$f['account_id'],$uuid,$before['sync_version'],$after['sync_version']])===$delta, "$mode pending versions present");
    $event=match($mode){'C'=>'api_key.deactivated','D','F'=>'api_key.revoked','E'=>'api_key.updated'};
    check((int)scalar($pdo,"SELECT COUNT(*) FROM audit_log WHERE user_id=? AND entity_type='api_key' AND entity_uuid=? AND event_type=?",[$f['user_id'],$uuid,$event])===$delta, "$mode expected audit events");
    if ($mode==='E') { check($after['expires_at']===$child['expires_at'], 'E second expiration wins'); }
    if ($mode==='F') { check(mutationCounts($pdo,$f)[1]===$limit, 'F quota filled without exceeding limit'); }
}

//--------------------------------------------------
// Create committed isolated fixtures
//--------------------------------------------------

function createFixture(PDO $pdo): array {
    $f = ['email' => 'api-key-concurrency-' . bin2hex(random_bytes(16)) . '@example.invalid',
          'user_uuid' => Uuid::v4(), 'account_uuid' => Uuid::v4()];
    $pdo->beginTransaction();
    try {
        $plan = scalar($pdo, "SELECT id FROM subscription_plans WHERE code='DATA' AND active=1 AND api_access_enabled=1", []);
        if (!$plan) { throw new RuntimeException('DATA plan missing.'); }
        $pdo->prepare("INSERT INTO users (uuid,email,status,email_verified_at,session_version) VALUES (?,?,'active',UTC_TIMESTAMP(),1)")->execute([$f['user_uuid'],$f['email']]);
        $f['user_id'] = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO accounts (uuid,name,account_type,status) VALUES (?,'API key concurrency test','personal','active')")->execute([$f['account_uuid']]);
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
                '/^api-key-concurrency-[a-f0-9]{32}@example\.invalid$/D',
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
                 WHERE (account_id = ? AND (created_by_user_id IS NULL OR created_by_user_id <> ?))
                    OR (created_by_user_id = ? AND account_id <> ?)',
                [$accountId, $userId, $userId, $accountId]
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

        $keys = $pdo->prepare('SELECT id, uuid FROM api_keys WHERE account_id = ? FOR UPDATE');
        $keys->execute([$accountId]);
        $keyRows = $keys->fetchAll();
        $deletions = [];
        foreach ($keyRows as $key) {
            foreach (['api_key_sync_queue', 'api_key_origins', 'api_key_datasets'] as $table) {
                $deletions[] = ["DELETE FROM $table WHERE api_key_id = ?", [$key['id']]];
            }
            $deletions[] = ["DELETE FROM audit_log WHERE entity_type = 'api_key' AND entity_uuid = ?", [$key['uuid']]];
            $deletions[] = ['DELETE FROM api_keys WHERE id = ? AND account_id = ?', [$key['id'], $accountId]];
        }
        $deletions = array_merge($deletions, [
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
        ]);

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
            ['api_keys', 'account_id', $accountId],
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

        foreach ($keyRows as $key) {
            foreach (['api_key_sync_queue', 'api_key_origins', 'api_key_datasets'] as $table) {
                if ((int)scalar($pdo, "SELECT COUNT(*) FROM $table WHERE api_key_id = ?", [$key['id']]) !== 0) {
                    throw new RuntimeException('Incomplete key dependency cleanup.');
                }
            }
            if ((int)scalar($pdo, "SELECT COUNT(*) FROM audit_log WHERE entity_type = 'api_key' AND entity_uuid = ?", [$key['uuid']]) !== 0) {
                throw new RuntimeException('Incomplete key audit cleanup.');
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
// Validate committed fixtures and concurrent quota enforcement
//--------------------------------------------------

$fixtures = [];
$failed = false;
try {
    echo "3DTilesNederland - API Key Concurrency Quota, Independent Account, Mutation and Rollback Tests (LOCAL)\n\n";
    $limit = (int)scalar($pdo, "SELECT max_api_keys FROM subscription_plans WHERE code='DATA' AND active=1 AND api_access_enabled=1", []);
    check($limit >= 2 && $limit <= 100, 'DATA quota within test bounds');
    for ($i = 0; $i < 2; ++$i) {
        $fixtures[] = createFixture($pdo);
        $f = $fixtures[$i];
        echo "Fixture: user {$f['user_id']}, account {$f['account_id']}, email {$f['email']}, user UUID {$f['user_uuid']}, account UUID {$f['account_uuid']}\n";
    }
    [$a, $b] = $fixtures;
    check($a['account_id'] !== $b['account_id'], 'Independent committed accounts');
    foreach ($fixtures as $f) {
        $sub = SubscriptionService::requireApiAccess($pdo, $f['account_id']);
        check($sub['max_api_keys'] === $limit, 'Fixture has expected DATA quota');
    }
    $pdo->beginTransaction();
    for ($i = 1; $i < $limit; ++$i) {
        $result = ApiKeyService::create($pdo, $a['user_id'], $a['account_id'], '1', 'Concurrency fixture ' . $i);
        unset($result);
    }
    $pdo->commit();
    check((int)scalar($pdo, 'SELECT COUNT(*) FROM api_keys WHERE account_id=?', [$a['account_id']]) === $limit - 1, 'Account A has one free slot');
    check((int)scalar($pdo, 'SELECT COUNT(*) FROM api_keys WHERE account_id=?', [$b['account_id']]) === 0, 'Account B is empty');
    check((int)scalar($pdo, "SELECT COUNT(*) FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.account_id=? AND q.sync_version=1 AND q.status='pending'", [$a['account_id']]) === $limit - 1, 'Initial pending queue entries committed');
    check((int)scalar($pdo, "SELECT COUNT(*) FROM audit_log WHERE user_id=? AND event_type='api_key.created'", [$a['user_id']]) === $limit - 1, 'Creation audit events committed');
    testLastSlot($pdo, $a, $limit);
    testIndependentAccounts($pdo, $a, $b, $limit);
    testMutationRace($pdo, $b, 'C', $limit);
    testMutationRace($pdo, $a, 'E', $limit);
    testMutationRace($pdo, $a, 'F', $limit);
    testMutationRace($pdo, $a, 'G', $limit);
    testMutationRace($pdo, $a, 'D', $limit);
} catch (Throwable $e) {
    $failed = true;
    fwrite(STDERR, 'Test failed: ' . get_class($e) . ' code=' . $e->getCode() . PHP_EOL);
} finally {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    foreach ($fixtures as $fixture) {
        try {
            cleanupTestUser($pdo, $fixture);
            check(true, 'Fixture cleanup committed');
        } catch (Throwable $e) {
            $failed = true;
            fwrite(STDERR, 'Cleanup failed; inspect fixture IDs above.' . PHP_EOL);
        }
    }
}
echo "\nPassed: $passed\nResult: " . ($failed ? 'FAILED' : 'OK') . PHP_EOL;
exit($failed ? 1 : 0);
