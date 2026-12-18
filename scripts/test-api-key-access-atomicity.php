<?php

declare(strict_types=1);

//--------------------------------------------------
// Require CLI execution and LOCAL environment
//--------------------------------------------------

if (PHP_SAPI !== 'cli') {
    exit(1);
}

if (getenv('MIGRATION_ENV') !== 'local') {
    throw new RuntimeException('Explicit LOCAL environment required.');
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/Uuid.php';
require_once __DIR__ . '/../lib/AccountAuthorization.php';
require_once __DIR__ . '/../lib/SubscriptionService.php';
require_once __DIR__ . '/../lib/ApiKeyService.php';
require_once __DIR__ . '/../lib/ApiKeyAccessService.php';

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
$datasetIds = [];
$versionIds = [];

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
        rows($pdo, 'SELECT o.* FROM api_key_origins o JOIN api_keys k ON k.id=o.api_key_id WHERE k.account_id=? ORDER BY o.id', [$account]),
        rows($pdo, 'SELECT d.* FROM api_key_datasets d JOIN api_keys k ON k.id=d.api_key_id WHERE k.account_id=? ORDER BY d.api_key_id,d.dataset_id', [$account]),
    ];
}

function exerciseFailure(PDO $pdo, int $account, int $owner, string $label,
    callable $operation, int $changedIndex, int $delta, ?int $conflictKey = null, ?int $conflictVersion = null): void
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
        check(count($partial[$changedIndex]) === count($prepared[$changedIndex]) + $delta,
            "$label: access assignment changed before failure");
        $otherIndex = $changedIndex === 3 ? 4 : 3;
        check($partial[$otherIndex] === $prepared[$otherIndex], "$label: other access type unchanged");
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
    check($after[3] === $before[3], "$label: origins restored");
    check($after[4] === $before[4], "$label: datasets restored");
}

 echo "3DTilesNederland - API Key Access Atomicity Tests (LOCAL)\n\n";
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
    //--------------------------------------------------
    // Create an isolated published dataset
    //--------------------------------------------------

    $code = 'atomicity_' . bin2hex(random_bytes(12));
    execute($pdo, "INSERT INTO datasets (uuid,code,name,status) VALUES (?,?,?,'active')",
        [Uuid::v4(), $code, json_encode(['en'=>'Atomicity test'], JSON_THROW_ON_ERROR)]);
    $datasetId = (int)$pdo->lastInsertId();
    $datasetIds[] = $datasetId;
    execute($pdo, "INSERT INTO dataset_versions (uuid,dataset_id,version,storage_prefix,status,published_at) VALUES (?,?,?,?,'published',UTC_TIMESTAMP())",
        [Uuid::v4(), $datasetId, '1', $code.'/current/']);
    $versionId = (int)$pdo->lastInsertId();
    $versionIds[] = $versionId;
    execute($pdo, 'UPDATE datasets SET current_version_id=? WHERE id=?', [$versionId,$datasetId]);
    execute($pdo, 'INSERT INTO subscription_plan_datasets (subscription_plan_id,dataset_id) VALUES (?,?)', [$plan,$datasetId]);

    //--------------------------------------------------
    // Exercise both failure modes for each mutation
    //--------------------------------------------------

    $origin = 'https://atomicity.example.com';
    foreach ([
        ['addOrigin', $origin, 3, 1],
        ['removeOrigin', $origin, 3, -1],
        ['addDataset', $code, 4, 1],
        ['removeDataset', $code, 4, -1],
    ] as [$method,$value,$index,$delta]) {
        $version = (int)scalar($pdo,'SELECT sync_version FROM api_keys WHERE id=?',[$id])+1;
        $operation = fn()=>ApiKeyAccessService::$method($pdo,$owner,$account,'1',$uuid,$value);
        exerciseFailure($pdo,$account,$owner,"$method / duplicate queue",$operation,$index,$delta,$id,$version);
        exerciseFailure($pdo,$account,$owner,"$method / audit failure",$operation,$index,$delta);
        $result = $operation();
        check($result === ($delta === 1 ? [$value] : []), "$method: normal mutation succeeds after fault injection");
        check((int)scalar($pdo,'SELECT sync_version FROM api_keys WHERE id=?',[$id]) === $version,
            "$method: normal mutation increments version exactly once");
    }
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
    ['api_key_datasets', 'dataset_id', $datasetIds],
    ['subscription_plan_datasets', 'dataset_id', $datasetIds],
    ['dataset_versions', 'dataset_id', $datasetIds],
    ['dataset_versions', 'id', $versionIds],
    ['datasets', 'id', $datasetIds],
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

exit($failed === 0 && $remainingRecords === 0 ? 0 : 1);
