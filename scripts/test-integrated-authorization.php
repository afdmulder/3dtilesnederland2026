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
require_once __DIR__ . '/../lib/UserStatusService.php';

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
// Simulate future API key management authorization
//--------------------------------------------------

function authorizeManagement(
    PDO $pdo,
    int $userId,
    int $accountId,
    string $sessionVersion = '1'
): array {
    $account = AccountAuthorization::requireOwner(
        $pdo,
        $userId,
        $accountId,
        true,
        $sessionVersion
    );

    $subscription = SubscriptionService::requireApiAccess(
        $pdo,
        $accountId,
        true
    );

    return [
        'account' => $account,
        'subscription' => $subscription,
        'entitled_datasets' =>
            SubscriptionService::getEntitledDatasets(
                $pdo,
                $subscription['plan_id'],
                true
            ),
        'available_datasets' =>
            SubscriptionService::getAvailableDatasets(
                $pdo,
                $subscription['plan_id'],
                true
            ),
    ];
}

//--------------------------------------------------
// Display test header
//--------------------------------------------------

echo "\n";
echo "==================================================\n";
echo "3DTilesNederland - Integrated Authorization Tests\n";
echo "==================================================\n\n";
echo "Environment: LOCAL\n\n";

//--------------------------------------------------
// Resolve existing subscription plans
//--------------------------------------------------

$plans = $pdo->query("
    SELECT code, id
    FROM subscription_plans
    WHERE code IN ('FREE', 'DATA')
")->fetchAll(PDO::FETCH_KEY_PAIR);

if (!isset($plans['FREE'], $plans['DATA'])) {
    throw new RuntimeException(
        'Required subscription plans are missing.'
    );
}

$freePlanId = (int) $plans['FREE'];
$dataPlanId = (int) $plans['DATA'];

//--------------------------------------------------
// Start temporary test transaction
//--------------------------------------------------

try {
    $pdo->beginTransaction();

    //--------------------------------------------------
    // Create isolated users and accounts
    //--------------------------------------------------

    $ownerId = createUser($pdo);
    $freeOwnerId = createUser($pdo);
    $organizationOwnerId = createUser($pdo);
    $editorId = createUser($pdo);
    $viewerId = createUser($pdo);
    $outsiderId = createUser($pdo);

    $personalId = createAccount(
        $pdo,
        'personal',
        $ownerId,
        $dataPlanId,
        'active'
    );

    $freeId = createAccount(
        $pdo,
        'personal',
        $freeOwnerId,
        $freePlanId,
        'free'
    );

    $organizationId = createAccount(
        $pdo,
        'organization',
        $organizationOwnerId,
        $dataPlanId,
        'active'
    );

    foreach ([
        $editorId => 'editor',
        $viewerId => 'viewer',
    ] as $userId => $role) {
        execute(
            $pdo,
            "INSERT INTO account_members (
                account_id,
                user_id,
                role
            )
            VALUES (?, ?, ?)",
            [$organizationId, $userId, $role]
        );
    }

    //--------------------------------------------------
    // Validate personal DATA account
    //--------------------------------------------------

    $result = authorizeManagement(
        $pdo, $ownerId, $personalId
    );

    check(
        $result['account']['role'] === 'owner',
        'Personal DATA owner authorized'
    );

    check(
        $result['subscription']['plan_code'] === 'DATA',
        'Correct DATA subscription returned'
    );

    check(
        $result['subscription']['max_api_keys'] === 5,
        'Correct API key quota returned'
    );

    check(
        $result['subscription']['max_origins_per_key'] === 10,
        'Correct origin quota returned'
    );

    $codes = array_column(
        $result['entitled_datasets'],
        'code'
    );

    sort($codes);

    check(
        $codes === [
            'buildings_nl',
            'forests_nl',
            'streetlights_nl',
            'trees_nl',
        ],
        'Correct four DATA entitlements returned'
    );

    check(
        $result['available_datasets'] === [],
        'Draft datasets unavailable for delivery'
    );

    //--------------------------------------------------
    // Validate FREE account
    //--------------------------------------------------

    check(
        AccountAuthorization::requireOwner(
            $pdo, $freeOwnerId, $freeId, true, '1'
        )['role'] === 'owner',
        'FREE owner retains account ownership'
    );

    expectDenied(
        fn() => authorizeManagement(
            $pdo, $freeOwnerId, $freeId
        ),
        'FREE owner denied API key creation authorization'
    );

    //--------------------------------------------------
    // Validate organization roles
    //--------------------------------------------------

    check(
        authorizeManagement(
            $pdo, $organizationOwnerId, $organizationId
        )['account']['role'] === 'owner',
        'Organization DATA owner authorized'
    );

    foreach ([
        $editorId => 'editor',
        $viewerId => 'viewer',
    ] as $userId => $role) {
        check(
            AccountAuthorization::requireMember(
                $pdo,
                $userId,
                $organizationId,
                true,
                '1'
            )['role'] === $role,
            "Organization {$role} retains read access"
        );

        expectDenied(
            fn() => authorizeManagement(
                $pdo, $userId, $organizationId
            ),
            "Organization {$role} denied key management"
        );
    }

    //--------------------------------------------------
    // Validate cross-account isolation
    //--------------------------------------------------

    expectDenied(
        fn() => authorizeManagement(
            $pdo, $outsiderId, $organizationId
        ),
        'Outsider denied API key management'
    );

    expectDenied(
        fn() => authorizeManagement(
            $pdo, $ownerId, $organizationId
        ),
        'Personal owner denied cross-account management'
    );

    //--------------------------------------------------
    // Validate cancellation and expiration
    //--------------------------------------------------

    execute(
        $pdo,
        "UPDATE account_subscriptions
         SET cancel_at_period_end = 1
         WHERE account_id = ?",
        [$personalId]
    );

    check(
        authorizeManagement(
            $pdo, $ownerId, $personalId
        )['subscription']['cancel_at_period_end'] === true,
        'Cancellation retains access during valid period'
    );

    execute(
        $pdo,
        "UPDATE account_subscriptions
         SET current_period_end = UTC_TIMESTAMP()
         WHERE account_id = ?",
        [$personalId]
    );

    expectDenied(
        fn() => authorizeManagement(
            $pdo, $ownerId, $personalId
        ),
        'Expired subscription denies management authorization'
    );

    expectDenied(
        fn() => SubscriptionService::requireApiAccess(
            $pdo, $personalId, true
        ),
        'Expired subscription denies effective API access'
    );

    execute(
        $pdo,
        "UPDATE account_subscriptions
         SET current_period_end =
                 UTC_TIMESTAMP() + INTERVAL 30 DAY,
             cancel_at_period_end = 0
         WHERE account_id = ?",
        [$personalId]
    );

    //--------------------------------------------------
    // Validate account suspension
    //--------------------------------------------------

    execute(
        $pdo,
        "UPDATE accounts
         SET status = 'suspended'
         WHERE id = ?",
        [$personalId]
    );

    expectDenied(
        fn() => authorizeManagement(
            $pdo, $ownerId, $personalId
        ),
        'Suspended account denies management'
    );

    expectDenied(
        fn() => SubscriptionService::requireApiAccess(
            $pdo, $personalId, true
        ),
        'Suspended account denies effective API access'
    );

    execute(
        $pdo,
        "UPDATE accounts
         SET status = 'active'
         WHERE id = ?",
        [$personalId]
    );

    //--------------------------------------------------
    // Validate personal owner suspension
    //--------------------------------------------------

    check(
        UserStatusService::suspend($pdo, $ownerId),
        'Personal owner suspended successfully'
    );

    expectDenied(
        fn() => authorizeManagement(
            $pdo, $ownerId, $personalId
        ),
        'Suspended personal owner denied management'
    );

    expectDenied(
        fn() => SubscriptionService::requireApiAccess(
            $pdo, $personalId, true
        ),
        'Suspended personal owner denies API access'
    );

    check(
        UserStatusService::reactivate($pdo, $ownerId),
        'Personal owner reactivated successfully'
    );

    expectDenied(
        fn() => authorizeManagement(
            $pdo, $ownerId, $personalId, '1'
        ),
        'Old session remains invalid after reactivation'
    );

    check(
        authorizeManagement(
            $pdo, $ownerId, $personalId, '2'
        )['account']['role'] === 'owner',
        'New session restores management authorization'
    );

    //--------------------------------------------------
    // Validate organization owner suspension
    //--------------------------------------------------

    check(
        UserStatusService::suspend(
            $pdo, $organizationOwnerId
        ),
        'Organization owner suspended successfully'
    );

    expectDenied(
        fn() => authorizeManagement(
            $pdo, $organizationOwnerId, $organizationId
        ),
        'Suspended organization owner denied management'
    );

    check(
        SubscriptionService::requireApiAccess(
            $pdo, $organizationId, true
        )['subscription_status'] === 'active',
        'Organization retains effective API access'
    );

    //--------------------------------------------------
    // Validate standalone subscription authorization
    //--------------------------------------------------

    check(
        SubscriptionService::requireApiAccess(
            $pdo, $personalId, true
        )['plan_code'] === 'DATA',
        'Standalone personal subscription authorization'
    );

} finally {

    //--------------------------------------------------
    // Always roll back temporary test data
    //--------------------------------------------------

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    echo "\nTemporary test transaction rolled back.\n\n";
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
