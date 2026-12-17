<?php

declare(strict_types=1);

//--------------------------------------------------
// Require CLI execution and LOCAL environment
//--------------------------------------------------

if (PHP_SAPI !== 'cli') {
    exit(1);
}

putenv('MIGRATION_ENV=local');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/Uuid.php';
require_once __DIR__ . '/../lib/AccountAuthorization.php';
require_once __DIR__ . '/../lib/SubscriptionService.php';
require_once __DIR__ . '/../lib/ApiKeyService.php';

$pdo = database_pdo();

if (
    getenv('APP_ENV') !== 'local'
    || $pdo->query('SELECT DATABASE()')->fetchColumn()
        !== 'u310942610_3dtiles_local'
) {
    throw new RuntimeException('LOCAL database required.');
}

//--------------------------------------------------
// Initialize test counters
//--------------------------------------------------

$passed = 0;
$failed = 0;

$userIds = [];
$accountIds = [];
$keyIds = [];

//--------------------------------------------------
// Test helpers
//--------------------------------------------------

function check(bool $condition, string $label): void
{
    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

function expectDenied(
    callable $callback,
    string $label
): void {
    try {
        $callback();
        check(false, $label);
    } catch (DomainException $e) {
        check(true, $label);
    }
}

function execute(
    PDO $pdo,
    string $sql,
    array $parameters = []
): void {
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
}

//--------------------------------------------------
// Create temporary user
//--------------------------------------------------

function createUser(PDO $pdo): int
{
    global $userIds;

    $uuid = Uuid::v4();

    execute(
        $pdo,
        "INSERT INTO users (
            uuid,
            email,
            status,
            email_verified_at,
            session_version
        )
        VALUES (
            ?, ?, 'active', UTC_TIMESTAMP(), 1
        )",
        [
            $uuid,
            $uuid . '@example.invalid',
        ]
    );

    $id = (int) $pdo->lastInsertId();

    $userIds[] = $id;

    return $id;
}

//--------------------------------------------------
// Create temporary account and subscription
//--------------------------------------------------

function createAccount(
    PDO $pdo,
    string $type,
    int $ownerId,
    int $planId,
    string $status
): int {
    global $accountIds;

    execute(
        $pdo,
        "INSERT INTO accounts (
            uuid,
            name,
            account_type,
            status
        )
        VALUES (?, ?, ?, 'active')",
        [
            Uuid::v4(),
            'Integrated authorization test',
            $type,
        ]
    );

    $accountId = (int) $pdo->lastInsertId();

    $accountIds[] = $accountId;

    execute(
        $pdo,
        "INSERT INTO account_members (
            account_id,
            user_id,
            role
        )
        VALUES (?, ?, 'owner')",
        [$accountId, $ownerId]
    );

    execute(
        $pdo,
        "INSERT INTO account_subscriptions (
            account_id,
            subscription_plan_id,
            status,
            current_period_start,
            current_period_end
        )
        VALUES (
            ?, ?, ?,
            UTC_TIMESTAMP() - INTERVAL 1 DAY,
            UTC_TIMESTAMP() + INTERVAL 30 DAY
        )",
        [$accountId, $planId, $status]
    );

    return $accountId;
}


//--------------------------------------------------
// Query and exception helpers
//--------------------------------------------------

function scalar(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchColumn();
}

function expectException(callable $callback, string $type, string $label): void
{
    try {
        $callback();
        check(false, $label);
    } catch (Throwable $e) {
        if (!$e instanceof $type) {
            throw $e;
        }
        check(true, $label);
    }
}

//--------------------------------------------------
// Inject an audit execution failure only in this test
//--------------------------------------------------

final class InjectedAuditFailure extends RuntimeException {}

final class AtomicityStatement extends PDOStatement
{
    public static bool $failAudit = false;

    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        if (self::$failAudit && preg_match(
            '/\bINSERT\s+INTO\s+`?audit_log`?\s*\(/i',
            $this->queryString
        )) {
            throw new InjectedAuditFailure('Injected audit failure.');
        }
        return parent::execute($params);
    }
}

function rows(PDO $pdo, string $sql, array $params): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function snapshot(PDO $pdo, int $account, int $owner): array
{
    return [
        rows($pdo, 'SELECT * FROM api_keys WHERE account_id=? ORDER BY id', [$account]),
        rows($pdo, 'SELECT q.* FROM api_key_sync_queue q JOIN api_keys k ON k.id=q.api_key_id WHERE k.account_id=? ORDER BY q.id', [$account]),
        rows($pdo, 'SELECT * FROM audit_log WHERE user_id=? ORDER BY id', [$owner]),
    ];
}

function exerciseFailure(PDO $pdo, int $account, int $owner, string $label,
    callable $operation, ?int $conflictKey = null, ?int $conflictVersion = null): void
{
    $before = snapshot($pdo, $account, $owner);
    $pdo->exec('SAVEPOINT atomicity_case');
    try {
        if ($conflictKey !== null) {
            execute($pdo, 'INSERT INTO api_key_sync_queue (api_key_id,sync_version,status) VALUES (?, ?, \'pending\')', [$conflictKey,$conflictVersion]);
        }
        $prepared = snapshot($pdo, $account, $owner);
        AtomicityStatement::$failAudit = $conflictKey === null;
        $expected = false;
        try {
            $operation();
        } catch (InjectedAuditFailure $e) {
            if ($conflictKey !== null) { throw $e; }
            $expected = true;
        } catch (PDOException $e) {
            if ($conflictKey === null || (int)($e->errorInfo[1] ?? 0) !== 1062
                || !str_contains((string)($e->errorInfo[2] ?? ''), 'uq_api_key_sync_version')) { throw $e; }
            $expected = true;
        } finally {
            AtomicityStatement::$failAudit = false;
        }
        check($expected, "$label: expected failure");
        $partial = snapshot($pdo, $account, $owner);
        check($partial[0] !== $prepared[0], "$label: key mutation occurred before failure");
        check($conflictKey !== null ? $partial[1] === $prepared[1] : count($partial[1]) === count($prepared[1])+1,
            "$label: expected queue state before rollback");
        check($partial[2] === $prepared[2], "$label: no audit event written");
    } finally {
        AtomicityStatement::$failAudit = false;
        $pdo->exec('ROLLBACK TO SAVEPOINT atomicity_case');
        $pdo->exec('RELEASE SAVEPOINT atomicity_case');
    }
    $after = snapshot($pdo, $account, $owner);
    check($after[0] === $before[0], "$label: key state restored");
    check($after[1] === $before[1], "$label: queue restored");
    check($after[2] === $before[2], "$label: audit state restored");
}

 echo "3DTilesNederland - API Key Atomicity Tests (LOCAL)\n\n";
try {
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AtomicityStatement::class, []]);
    $pdo->beginTransaction();
    $plan = (int)scalar($pdo, "SELECT id FROM subscription_plans WHERE code='DATA'");
    if ($plan <= 0) { throw new RuntimeException('DATA plan missing.'); }
    $owner = createUser($pdo);
    $account = createAccount($pdo, 'personal', $owner, $plan, 'active');
    $key = ApiKeyService::create($pdo,$owner,$account,'1','Atomicity test');
    $uuid = $key['uuid'];
    unset($key);
    $id = (int)scalar($pdo,'SELECT id FROM api_keys WHERE uuid=?',[$uuid]);
    $keyIds[] = $id;
    $expiry = gmdate('Y-m-d H:i:s',time()+86400);
    foreach (['deactivate','revoke','update','reactivate'] as $method) {
        if ($method === 'reactivate') {
            ApiKeyService::deactivate($pdo,$owner,$account,'1',$uuid);
        }
        $version = (int)scalar($pdo,'SELECT sync_version FROM api_keys WHERE id=?',[$id])+1;
        $operation = $method === 'update'
            ? fn()=>ApiKeyService::update($pdo,$owner,$account,'1',$uuid,'Atomicity test',null,$expiry)
            : fn()=>ApiKeyService::$method($pdo,$owner,$account,'1',$uuid);
        exerciseFailure($pdo,$account,$owner,"$method / duplicate queue",$operation,$id,$version);
        exerciseFailure($pdo,$account,$owner,"$method / audit failure",$operation);
    }
    exerciseFailure($pdo,$account,$owner,'create / audit failure',function() use ($pdo,$owner,$account,&$keyIds): void {
        try { ApiKeyService::create($pdo,$owner,$account,'1','Atomicity create'); }
        finally {
            $id = (int)scalar($pdo,"SELECT id FROM api_keys WHERE account_id=? AND name='Atomicity create'",[$account]);
            if ($id > 0) { $keyIds[] = $id; }
        }
    });
    // Verify that a normal mutation still succeeds after fault injection.
    $result = ApiKeyService::reactivate($pdo,$owner,$account,'1',$uuid);
    check($result['status']==='active','Normal mutation succeeds after fault injection');
} catch (Throwable $e) {
    $failed++;
    echo '[FAIL] Unexpected exception: '.get_class($e)."\n";
} finally {
    AtomicityStatement::$failAudit = false;
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    echo "\nTemporary test transaction rolled back.\n";
}

//--------------------------------------------------
// Verify rollback of temporary records
//--------------------------------------------------

$remainingRecords = 0;

foreach ([
    ['users', 'id', $userIds],
    ['accounts', 'id', $accountIds],
    ['account_members', 'account_id', $accountIds],
    ['account_subscriptions', 'account_id', $accountIds],
    ['audit_log', 'user_id', $userIds],
    ['api_keys', 'account_id', $accountIds],
    ['api_key_sync_queue', 'api_key_id', $keyIds],
    ['api_key_origins', 'api_key_id', $keyIds],
    ['api_key_datasets', 'api_key_id', $keyIds],
] as [$table, $column, $ids]) {

    $remaining = 0;

    $statement = $pdo->prepare(
        "SELECT COUNT(*)
         FROM {$table}
         WHERE {$column} = ?"
    );

    foreach ($ids as $id) {
        $statement->execute([$id]);

        $remaining += (int) $statement->fetchColumn();
    }

    $remainingRecords += $remaining;

    check(
        $remaining === 0,
        "Rollback removed temporary {$table}"
    );
}

//--------------------------------------------------
// Display test summary
//--------------------------------------------------

echo "\n";
echo "==================================================\n";
echo "Test summary\n";
echo "==================================================\n";

echo "Passed:            {$passed}\n";
echo "Failed:            {$failed}\n";
echo "Total:             " . ($passed + $failed) . "\n";
echo "Remaining records: {$remainingRecords}\n";

echo "==================================================\n\n";

exit($failed === 0 ? 0 : 1);
