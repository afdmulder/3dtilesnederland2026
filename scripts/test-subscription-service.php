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
require_once __DIR__ . '/../lib/SubscriptionService.php';

//--------------------------------------------------
// Initialize database connection
//--------------------------------------------------

$pdo = database_pdo();

if (
    getenv('APP_ENV') !== 'local'
    || $pdo->query('SELECT DATABASE()')->fetchColumn()
        !== 'u310942610_3dtiles_local'
) {
    throw new RuntimeException('LOCAL database required.');
}

//--------------------------------------------------
// Initialize test counters and fixtures
//--------------------------------------------------

$passed = 0;
$failed = 0;

$fixtures = [
    'users' => [],
    'accounts' => [],
    'subscription_plans' => [],
    'datasets' => [],
    'dataset_versions' => [],
];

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

function expectException(
    callable $callback,
    string $exceptionClass,
    string $label
): void {
    try {
        $callback();
        check(false, $label);
    } catch (Throwable $e) {
        if (!$e instanceof $exceptionClass) {
            throw $e;
        }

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

function rememberFixture(
    PDO $pdo,
    string $table
): int {
    global $fixtures;

    $id = (int) $pdo->lastInsertId();

    $fixtures[$table][] = $id;

    return $id;
}

//--------------------------------------------------
// Create temporary subscription plan
//--------------------------------------------------

function createTestPlan(
    PDO $pdo,
    bool $apiEnabled,
    bool $active = true
): int {
    execute(
        $pdo,
        "INSERT INTO subscription_plans (
            code,
            name,
            price_monthly_cents,
            api_access_enabled,
            max_api_keys,
            max_origins_per_key,
            active
        )
        VALUES (
            ?,
            JSON_OBJECT('nl', 'Test', 'en', 'Test'),
            ?, ?, ?, ?, ?
        )",
        [
            'TEST_' . bin2hex(random_bytes(8)),
            $apiEnabled ? 500 : 0,
            (int) $apiEnabled,
            $apiEnabled ? 5 : 0,
            $apiEnabled ? 10 : 0,
            (int) $active,
        ]
    );

    return rememberFixture($pdo, 'subscription_plans');
}

//--------------------------------------------------
// Create temporary user
//--------------------------------------------------

function createTestUser(PDO $pdo): int
{
    $uuid = Uuid::v4();

    execute(
        $pdo,
        "INSERT INTO users (
            uuid,
            email,
            status,
            email_verified_at
        )
        VALUES (?, ?, 'active', UTC_TIMESTAMP())",
        [
            $uuid,
            $uuid . '@example.invalid',
        ]
    );

    return rememberFixture($pdo, 'users');
}

//--------------------------------------------------
// Create temporary account
//--------------------------------------------------

function createTestAccount(
    PDO $pdo,
    string $accountType = 'personal'
): int {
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
            'Subscription test account',
            $accountType,
        ]
    );

    return rememberFixture($pdo, 'accounts');
}

//--------------------------------------------------
// Create temporary dataset and optional version
//--------------------------------------------------

function createTestDataset(
    PDO $pdo,
    int $planId,
    string $datasetStatus,
    ?string $versionStatus,
    bool $entitled = true
): array {
    $code = 'test_' . bin2hex(random_bytes(8));

    execute(
        $pdo,
        "INSERT INTO datasets (
            uuid,
            code,
            name,
            status
        )
        VALUES (
            ?, ?,
            JSON_OBJECT('nl', 'Test', 'en', 'Test'),
            ?
        )",
        [
            Uuid::v4(),
            $code,
            $datasetStatus,
        ]
    );

    $datasetId = rememberFixture($pdo, 'datasets');

    $versionId = null;

    if ($versionStatus !== null) {
        execute(
            $pdo,
            "INSERT INTO dataset_versions (
                uuid,
                dataset_id,
                version,
                storage_prefix,
                entrypoint,
                status,
                published_at
            )
            VALUES (
                ?, ?, '1.0.0', ?,
                'tileset.json', ?, ?
            )",
            [
                Uuid::v4(),
                $datasetId,
                $code . '/current/',
                $versionStatus,
                $versionStatus === 'published'
                    ? gmdate('Y-m-d H:i:s')
                    : null,
            ]
        );

        $versionId = rememberFixture(
            $pdo,
            'dataset_versions'
        );

        execute(
            $pdo,
            "UPDATE datasets
             SET current_version_id = ?
             WHERE id = ?",
            [$versionId, $datasetId]
        );
    }

    if ($entitled) {
        execute(
            $pdo,
            "INSERT INTO subscription_plan_datasets (
                subscription_plan_id,
                dataset_id
            )
            VALUES (?, ?)",
            [$planId, $datasetId]
        );
    }

    return [
        'id' => $datasetId,
        'code' => $code,
        'version_id' => $versionId,
    ];
}

//--------------------------------------------------
// Display test header
//--------------------------------------------------

echo "\n";
echo "==================================================\n";
echo "3DTilesNederland - Subscription Service Tests\n";
echo "==================================================\n\n";

echo "Environment: LOCAL\n\n";

//--------------------------------------------------
// Validate input and transaction requirements
//--------------------------------------------------

expectException(
    fn() => SubscriptionService::getSubscription($pdo, 0),
    InvalidArgumentException::class,
    'Invalid account ID rejected'
);

expectException(
    fn() => SubscriptionService::getEntitledDatasets($pdo, 0),
    InvalidArgumentException::class,
    'Invalid entitlement plan ID rejected'
);

expectException(
    fn() => SubscriptionService::getAvailableDatasets($pdo, 0),
    InvalidArgumentException::class,
    'Invalid availability plan ID rejected'
);

expectException(
    fn() => SubscriptionService::getSubscription($pdo, 1, true),
    LogicException::class,
    'Subscription locking requires transaction'
);

expectException(
    fn() => SubscriptionService::getEntitledDatasets($pdo, 1, true),
    LogicException::class,
    'Entitlement locking requires transaction'
);

expectException(
    fn() => SubscriptionService::getAvailableDatasets($pdo, 1, true),
    LogicException::class,
    'Availability locking requires transaction'
);

//--------------------------------------------------
// Start temporary test transaction
//--------------------------------------------------

try {
    $pdo->beginTransaction();

    //--------------------------------------------------
    // Create isolated test plans and account
    //--------------------------------------------------

    $freePlanId = createTestPlan($pdo, false);
    $dataPlanId = createTestPlan($pdo, true);
    $inactivePlanId = createTestPlan($pdo, true, false);

    $ownerId = createTestUser($pdo);
    $accountId = createTestAccount($pdo);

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

    //--------------------------------------------------
    // Test account without subscription
    //--------------------------------------------------

    check(
        SubscriptionService::getSubscription(
            $pdo, $accountId
        ) === null,
        'Account without subscription returns null'
    );

    expectException(
        fn() => SubscriptionService::requireApiAccess(
            $pdo, $accountId
        ),
        DomainException::class,
        'Account without subscription denied API access'
    );

    //--------------------------------------------------
    // Create FREE subscription
    //--------------------------------------------------

    execute(
        $pdo,
        "INSERT INTO account_subscriptions (
            account_id,
            subscription_plan_id,
            status
        )
        VALUES (?, ?, 'free')",
        [$accountId, $freePlanId]
    );

    $subscription = SubscriptionService::getSubscription(
        $pdo, $accountId
    );

    check(
        $subscription['plan_id'] === $freePlanId,
        'FREE subscription plan returned'
    );

    check(
        $subscription['api_access_enabled'] === false,
        'FREE plan has no API access'
    );

    check(
        $subscription['max_api_keys'] === 0,
        'FREE plan has zero API keys'
    );

    expectException(
        fn() => SubscriptionService::requireApiAccess(
            $pdo, $accountId
        ),
        DomainException::class,
        'FREE subscription denied API access'
    );

    //--------------------------------------------------
    // Activate temporary DATA subscription
    //--------------------------------------------------

    execute(
        $pdo,
        "UPDATE account_subscriptions
         SET subscription_plan_id = ?,
             status = 'active',
             current_period_start =
                 UTC_TIMESTAMP() - INTERVAL 1 DAY,
             current_period_end =
                 UTC_TIMESTAMP() + INTERVAL 30 DAY
         WHERE account_id = ?",
        [$dataPlanId, $accountId]
    );

    $subscription = SubscriptionService::requireApiAccess(
        $pdo, $accountId, true
    );

    check(
        $subscription['plan_id'] === $dataPlanId,
        'Active DATA subscription accepted'
    );

    check(
        $subscription['max_api_keys'] === 5,
        'DATA API key limit returned'
    );

    check(
        $subscription['max_origins_per_key'] === 10,
        'DATA origin limit returned'
    );

    check(
        $subscription['period_valid'] === true,
        'Current subscription period is valid'
    );

    //--------------------------------------------------
    // Verify limits are read dynamically
    //--------------------------------------------------

    execute(
        $pdo,
        "UPDATE subscription_plans
         SET max_api_keys = 7,
             max_origins_per_key = 12
         WHERE id = ?",
        [$dataPlanId]
    );

    $subscription = SubscriptionService::requireApiAccess(
        $pdo, $accountId, true
    );

    check(
        $subscription['max_api_keys'] === 7
        && $subscription['max_origins_per_key'] === 12,
        'Subscription limits are read dynamically'
    );

    //--------------------------------------------------
    // Validate all subscription statuses
    //--------------------------------------------------

    foreach ([
        'free',
        'incomplete',
        'unpaid',
        'paused',
        'cancelled',
    ] as $status) {
        execute(
            $pdo,
            "UPDATE account_subscriptions
             SET status = ?
             WHERE account_id = ?",
            [$status, $accountId]
        );

        expectException(
            fn() => SubscriptionService::requireApiAccess(
                $pdo, $accountId, true
            ),
            DomainException::class,
            "Subscription status {$status} denied"
        );
    }

    execute(
        $pdo,
        "UPDATE account_subscriptions
         SET status = 'trialing'
         WHERE account_id = ?",
        [$accountId]
    );

    check(
        SubscriptionService::requireApiAccess(
            $pdo, $accountId, true
        )['subscription_status'] === 'trialing',
        'Trialing subscription accepted'
    );

    execute(
        $pdo,
        "UPDATE account_subscriptions
         SET status = 'past_due'
         WHERE account_id = ?",
        [$accountId]
    );

    check(
        SubscriptionService::requireApiAccess(
            $pdo, $accountId, true
        )['subscription_status'] === 'past_due',
        'Past due subscription accepted'
    );

    //--------------------------------------------------
    // Validate cancellation at period end
    //--------------------------------------------------

    execute(
        $pdo,
        "UPDATE account_subscriptions
         SET status = 'active',
             cancel_at_period_end = 1
         WHERE account_id = ?",
        [$accountId]
    );

    check(
        SubscriptionService::requireApiAccess(
            $pdo, $accountId, true
        )['cancel_at_period_end'] === true,
        'Cancellation at period end retains access'
    );

    //--------------------------------------------------
    // Validate subscription period boundaries
    //--------------------------------------------------

    $periodCases = [
        'Expired period' => [
            'UTC_TIMESTAMP() - INTERVAL 30 DAY',
            'UTC_TIMESTAMP() - INTERVAL 1 DAY',
        ],
        'Future period' => [
            'UTC_TIMESTAMP() + INTERVAL 1 DAY',
            'UTC_TIMESTAMP() + INTERVAL 30 DAY',
        ],
        'Missing period start' => [
            'NULL',
            'UTC_TIMESTAMP() + INTERVAL 30 DAY',
        ],
        'Missing period end' => [
            'UTC_TIMESTAMP() - INTERVAL 1 DAY',
            'NULL',
        ],
        'Period ends now' => [
            'UTC_TIMESTAMP() - INTERVAL 1 DAY',
            'UTC_TIMESTAMP()',
        ],
        'Reversed period' => [
            'UTC_TIMESTAMP() + INTERVAL 1 DAY',
            'UTC_TIMESTAMP() - INTERVAL 1 DAY',
        ],
    ];

    foreach ($periodCases as $label => [$start, $end]) {
        execute(
            $pdo,
            "UPDATE account_subscriptions
             SET current_period_start = {$start},
                 current_period_end = {$end}
             WHERE account_id = ?",
            [$accountId]
        );

        expectException(
            fn() => SubscriptionService::requireApiAccess(
                $pdo, $accountId, true
            ),
            DomainException::class,
            "{$label} denied"
        );
    }

    //--------------------------------------------------
    // Restore valid subscription period
    //--------------------------------------------------

    execute(
        $pdo,
        "UPDATE account_subscriptions
         SET current_period_start = UTC_TIMESTAMP(),
             current_period_end =
                 UTC_TIMESTAMP() + INTERVAL 30 DAY,
             cancel_at_period_end = 0
         WHERE account_id = ?",
        [$accountId]
    );

    check(
        SubscriptionService::requireApiAccess(
            $pdo, $accountId, true
        )['period_valid'] === true,
        'Period starting now accepted'
    );

    //--------------------------------------------------
    // Validate disabled and inactive plans
    //--------------------------------------------------

    foreach ([
        'API-disabled plan' => $freePlanId,
        'Inactive plan' => $inactivePlanId,
    ] as $label => $planId) {
        execute(
            $pdo,
            "UPDATE account_subscriptions
             SET subscription_plan_id = ?
             WHERE account_id = ?",
            [$planId, $accountId]
        );

        expectException(
            fn() => SubscriptionService::requireApiAccess(
                $pdo, $accountId, true
            ),
            DomainException::class,
            "{$label} denied"
        );
    }

    execute(
        $pdo,
        "UPDATE account_subscriptions
         SET subscription_plan_id = ?
         WHERE account_id = ?",
        [$dataPlanId, $accountId]
    );

    //--------------------------------------------------
    // Validate account statuses
    //--------------------------------------------------

    foreach (['suspended', 'deleted'] as $status) {
        execute(
            $pdo,
            "UPDATE accounts
             SET status = ?
             WHERE id = ?",
            [$status, $accountId]
        );

        expectException(
            fn() => SubscriptionService::requireApiAccess(
                $pdo, $accountId, true
            ),
            DomainException::class,
            "Account status {$status} denied"
        );
    }

    execute(
        $pdo,
        "UPDATE accounts
         SET status = 'active'
         WHERE id = ?",
        [$accountId]
    );

    //--------------------------------------------------
    // Validate personal account owner statuses
    //--------------------------------------------------

    foreach ([
        'pending',
        'suspended',
        'deleted',
    ] as $status) {
        execute(
            $pdo,
            "UPDATE users
             SET status = ?
             WHERE id = ?",
            [$status, $ownerId]
        );

        expectException(
            fn() => SubscriptionService::requireApiAccess(
                $pdo, $accountId, true
            ),
            DomainException::class,
            "Personal owner status {$status} denied"
        );
    }

    execute(
        $pdo,
        "UPDATE users
         SET status = 'active',
             email_verified_at = NULL
         WHERE id = ?",
        [$ownerId]
    );

    expectException(
        fn() => SubscriptionService::requireApiAccess(
            $pdo, $accountId, true
        ),
        DomainException::class,
        'Unverified personal owner denied'
    );

    execute(
        $pdo,
        "UPDATE users
         SET email_verified_at = UTC_TIMESTAMP()
         WHERE id = ?",
        [$ownerId]
    );

    //--------------------------------------------------
    // Validate missing and multiple personal owners
    //--------------------------------------------------

    execute(
        $pdo,
        "UPDATE account_members
         SET role = 'viewer'
         WHERE account_id = ?
           AND user_id = ?",
        [$accountId, $ownerId]
    );

    expectException(
        fn() => SubscriptionService::requireApiAccess(
            $pdo, $accountId, true
        ),
        DomainException::class,
        'Personal account without owner denied'
    );

    execute(
        $pdo,
        "UPDATE account_members
         SET role = 'owner'
         WHERE account_id = ?
           AND user_id = ?",
        [$accountId, $ownerId]
    );

    $secondOwnerId = createTestUser($pdo);

    execute(
        $pdo,
        "INSERT INTO account_members (
            account_id,
            user_id,
            role
        )
        VALUES (?, ?, 'owner')",
        [$accountId, $secondOwnerId]
    );

    expectException(
        fn() => SubscriptionService::requireApiAccess(
            $pdo, $accountId, true
        ),
        DomainException::class,
        'Personal account with multiple owners denied'
    );

    execute(
        $pdo,
        "DELETE FROM account_members
         WHERE account_id = ?
           AND user_id = ?",
        [$accountId, $secondOwnerId]
    );

    //--------------------------------------------------
    // Validate organization account independence
    //--------------------------------------------------

    $organizationId = createTestAccount(
        $pdo, 'organization'
    );

    execute(
        $pdo,
        "INSERT INTO account_members (
            account_id,
            user_id,
            role
        )
        VALUES (?, ?, 'owner')",
        [$organizationId, $ownerId]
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
            ?, ?, 'active',
            UTC_TIMESTAMP() - INTERVAL 1 DAY,
            UTC_TIMESTAMP() + INTERVAL 30 DAY
        )",
        [$organizationId, $dataPlanId]
    );

    execute(
        $pdo,
        "UPDATE users
         SET status = 'suspended'
         WHERE id = ?",
        [$ownerId]
    );

    check(
        SubscriptionService::requireApiAccess(
            $pdo, $organizationId, true
        )['account_type'] === 'organization',
        'Organization access independent of member status'
    );

    execute(
        $pdo,
        "UPDATE users
         SET status = 'active'
         WHERE id = ?",
        [$ownerId]
    );

    check(
        SubscriptionService::requireApiAccess(
            $pdo, $accountId, true
        )['account_status'] === 'active',
        'Personal account access restored'
    );

    //--------------------------------------------------
    // Create isolated dataset fixtures
    //--------------------------------------------------

    $published = createTestDataset(
        $pdo, $dataPlanId, 'active', 'published'
    );

    createTestDataset(
        $pdo, $dataPlanId, 'active', null
    );

    createTestDataset(
        $pdo, $dataPlanId, 'active', 'draft'
    );

    createTestDataset(
        $pdo, $dataPlanId, 'active', 'deprecated'
    );

    createTestDataset(
        $pdo, $dataPlanId, 'active', 'archived'
    );

    createTestDataset(
        $pdo, $dataPlanId, 'draft', 'published'
    );

    createTestDataset(
        $pdo, $dataPlanId, 'inactive', 'published'
    );

    createTestDataset(
        $pdo, $dataPlanId, 'archived', 'published'
    );

    $notEntitled = createTestDataset(
        $pdo, $dataPlanId, 'active', 'published', false
    );

    //--------------------------------------------------
    // Validate dataset entitlements
    //--------------------------------------------------

    $entitled = SubscriptionService::getEntitledDatasets(
        $pdo, $dataPlanId, true
    );

    check(
        count($entitled) === 8,
        'All eight entitled datasets returned'
    );

    check(
        !in_array(
            $notEntitled['id'],
            array_column($entitled, 'id'),
            true
        ),
        'Non-entitled dataset excluded'
    );

    check(
        SubscriptionService::getEntitledDatasets(
            $pdo, $freePlanId
        ) === [],
        'FREE plan has no dataset entitlements'
    );

    //--------------------------------------------------
    // Validate available datasets
    //--------------------------------------------------

    $available = SubscriptionService::getAvailableDatasets(
        $pdo, $dataPlanId, true
    );

    check(
        count($available) === 1,
        'Only active published entitled dataset available'
    );

    check(
        ($available[0]['id'] ?? null) === $published['id'],
        'Correct available dataset returned'
    );

    check(
        ($available[0]['version_id'] ?? null)
            === $published['version_id'],
        'Correct current version returned'
    );

    check(
        ($available[0]['storage_prefix'] ?? null)
            === $published['code'] . '/current/',
        'Correct storage prefix returned'
    );

    check(
        ($available[0]['entrypoint'] ?? null)
            === 'tileset.json',
        'Correct tileset entrypoint returned'
    );

    check(
        SubscriptionService::getAvailableDatasets(
            $pdo, $freePlanId
        ) === [],
        'FREE plan has no available datasets'
    );

    //--------------------------------------------------
    // Validate dataset publication changes
    //--------------------------------------------------

    execute(
        $pdo,
        "UPDATE dataset_versions
         SET status = 'deprecated'
         WHERE id = ?",
        [$published['version_id']]
    );

    check(
        SubscriptionService::getAvailableDatasets(
            $pdo, $dataPlanId, true
        ) === [],
        'Deprecated current version no longer available'
    );

    execute(
        $pdo,
        "UPDATE dataset_versions
         SET status = 'published'
         WHERE id = ?",
        [$published['version_id']]
    );

    check(
        count(
            SubscriptionService::getAvailableDatasets(
                $pdo, $dataPlanId, true
            )
        ) === 1,
        'Republished version available again'
    );

    //--------------------------------------------------
    // Validate entitlement removal
    //--------------------------------------------------

    execute(
        $pdo,
        "DELETE FROM subscription_plan_datasets
         WHERE subscription_plan_id = ?
           AND dataset_id = ?",
        [$dataPlanId, $published['id']]
    );

    check(
        SubscriptionService::getAvailableDatasets(
            $pdo, $dataPlanId, true
        ) === [],
        'Removed entitlement immediately excludes dataset'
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

foreach ($fixtures as $table => $ids) {
    $remaining = 0;

    $statement = $pdo->prepare(
        "SELECT COUNT(*) FROM {$table} WHERE id = ?"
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
// Verify rollback of related records
//--------------------------------------------------

foreach ([
    'account_members' => 'account_id',
    'account_subscriptions' => 'account_id',
    'subscription_plan_datasets' => 'subscription_plan_id',
] as $table => $column) {
    $ids = $table === 'subscription_plan_datasets'
        ? $fixtures['subscription_plans']
        : $fixtures['accounts'];

    $remaining = 0;

    $statement = $pdo->prepare(
        "SELECT COUNT(*) FROM {$table} WHERE {$column} = ?"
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
