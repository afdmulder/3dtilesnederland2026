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
// Initialize test counters and fixture tracking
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


function execute(
    PDO $pdo,
    string $sql,
    array $params = []
): void {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
}


function scalar(
    PDO $pdo,
    string $sql,
    array $params = []
): mixed {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}


function expectException(
    callable $callback,
    string $type,
    string $label,
    ?string $message = null
): void {

    try {

        $callback();

        check(false, $label);

    } catch (Throwable $exception) {

        if (!$exception instanceof $type) {
            throw $exception;
        }

        check(
            $message === null
            || $exception->getMessage() === $message,
            $label
        );
    }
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
        ) VALUES (
            ?, ?, 'active', UTC_TIMESTAMP(), 1
        )",
        [
            $uuid,
            'api-key-access-' . $uuid . '@example.invalid',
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
    int $ownerId,
    int $planId,
    string $type = 'personal'
): int {

    global $accountIds;

    execute(
        $pdo,
        "INSERT INTO accounts (
            uuid,
            name,
            account_type,
            status
        ) VALUES (?, ?, ?, 'active')",
        [
            Uuid::v4(),
            'API key access test',
            $type,
        ]
    );

    $id = (int) $pdo->lastInsertId();

    $accountIds[] = $id;

    execute(
        $pdo,
        "INSERT INTO account_members (
            account_id,
            user_id,
            role
        ) VALUES (?, ?, 'owner')",
        [$id, $ownerId]
    );

    execute(
        $pdo,
        "INSERT INTO account_subscriptions (
            account_id,
            subscription_plan_id,
            status,
            current_period_start,
            current_period_end
        ) VALUES (
            ?, ?, 'active',
            UTC_TIMESTAMP() - INTERVAL 1 DAY,
            UTC_TIMESTAMP() + INTERVAL 30 DAY
        )",
        [$id, $planId]
    );

    return $id;
}


//--------------------------------------------------
// Create temporary API key
//--------------------------------------------------

function createKey(
    PDO $pdo,
    int $userId,
    int $accountId
): array {

    global $keyIds;

    $key = ApiKeyService::create(
        $pdo,
        $userId,
        $accountId,
        '1',
        'Access test key'
    );

    $id = (int) scalar(
        $pdo,
        'SELECT id FROM api_keys
         WHERE account_id = ? AND uuid = ?',
        [$accountId, $key['uuid']]
    );

    $keyIds[] = $id;

    return [
        'id' => $id,
        'uuid' => $key['uuid'],
    ];
}


//--------------------------------------------------
// Retrieve synchronization and audit state
//--------------------------------------------------

function getState(
    PDO $pdo,
    array $key
): array {

    return [
        'version' => (int) scalar(
            $pdo,
            'SELECT sync_version FROM api_keys WHERE id = ?',
            [$key['id']]
        ),
        'queue' => (int) scalar(
            $pdo,
            'SELECT COUNT(*) FROM api_key_sync_queue
             WHERE api_key_id = ?',
            [$key['id']]
        ),
        'audit' => (int) scalar(
            $pdo,
            "SELECT COUNT(*) FROM audit_log
             WHERE entity_type = 'api_key'
               AND entity_uuid = ?",
            [$key['uuid']]
        ),
    ];
}


//--------------------------------------------------
// Verify mutation side effects
//--------------------------------------------------

function checkMutation(
    PDO $pdo,
    array $key,
    array $before,
    int $accountId,
    int $userId,
    string $event,
    string $origin
): void {

    $after = getState($pdo, $key);

    check(
        $after['version'] === $before['version'] + 1,
        'Synchronization version incremented'
    );

    check(
        $after['queue'] === $before['queue'] + 1,
        'Synchronization queue entry added'
    );

    check(
        $after['audit'] === $before['audit'] + 1,
        'Audit event added'
    );

    check(
        (int) scalar(
            $pdo,
            "SELECT COUNT(*) FROM api_key_sync_queue
             WHERE api_key_id = ?
               AND sync_version = ?
               AND status = 'pending'",
            [$key['id'], $after['version']]
        ) === 1,
        'Correct pending synchronization entry'
    );

    $statement = $pdo->prepare(
        "SELECT metadata
         FROM audit_log
         WHERE entity_type = 'api_key'
           AND entity_uuid = ?
           AND event_type = ?
           AND user_id = ?
         ORDER BY id DESC
         LIMIT 1"
    );

    $statement->execute([
        $key['uuid'],
        $event,
        $userId,
    ]);

    $metadata = json_decode(
        (string) $statement->fetchColumn(),
        true
    );

    check(
        is_array($metadata)
        && ($metadata['origin'] ?? null) === $origin
        && ($metadata['account_id'] ?? null) === $accountId
        && ($metadata['sync_version'] ?? null) === $after['version'],
        'Correct audit metadata'
    );
}


//--------------------------------------------------
// Resolve existing subscription plans
//--------------------------------------------------

$plans = $pdo->query(
    "SELECT code, id
     FROM subscription_plans
     WHERE code IN ('FREE', 'DATA')"
)->fetchAll(PDO::FETCH_KEY_PAIR);

if (!isset($plans['FREE'], $plans['DATA'])) {
    throw new RuntimeException('Required plans missing.');
}

$maxOrigins = (int) scalar(
    $pdo,
    'SELECT max_origins_per_key
     FROM subscription_plans
     WHERE id = ?',
    [(int) $plans['DATA']]
);

if ($maxOrigins < 5 || $maxOrigins > 100) {
    throw new RuntimeException('Unexpected DATA origin quota.');
}

echo "\n3DTilesNederland - API Key Access Tests (LOCAL)\n";
echo "DATA origin quota: {$maxOrigins}\n\n";


//--------------------------------------------------
// Execute functional tests
//--------------------------------------------------

try {

    //--------------------------------------------------
    // Transaction requirements
    //--------------------------------------------------

    echo "\n=== Transaction requirements ===\n\n";

    foreach (['addOrigin', 'removeOrigin'] as $method) {

        expectException(
            fn() => ApiKeyAccessService::$method(
                $pdo,
                1,
                1,
                '1',
                Uuid::v4(),
                'https://example.com'
            ),
            LogicException::class,
            "{$method} requires transaction"
        );
    }

    $pdo->beginTransaction();


    //--------------------------------------------------
    // Create isolated fixtures
    //--------------------------------------------------

    $owner = createUser($pdo);
    $orgOwner = createUser($pdo);
    $editor = createUser($pdo);
    $viewer = createUser($pdo);
    $outsider = createUser($pdo);

    $account = createAccount(
        $pdo,
        $owner,
        (int) $plans['DATA']
    );

    $org = createAccount(
        $pdo,
        $orgOwner,
        (int) $plans['DATA'],
        'organization'
    );

    foreach ([
        $editor => 'editor',
        $viewer => 'viewer',
    ] as $id => $role) {

        execute(
            $pdo,
            'INSERT INTO account_members (
                account_id, user_id, role
             ) VALUES (?, ?, ?)',
            [$org, $id, $role]
        );
    }

    $key = createKey($pdo, $owner, $account);
    $orgKey = createKey($pdo, $orgOwner, $org);

    $get = fn() => ApiKeyAccessService::getOrigins(
        $pdo, $owner, $account, '1', $key['uuid']
    );

    $add = fn(string $origin) =>
        ApiKeyAccessService::addOrigin(
            $pdo, $owner, $account, '1',
            $key['uuid'], $origin
        );

    $remove = fn(string $origin) =>
        ApiKeyAccessService::removeOrigin(
            $pdo, $owner, $account, '1',
            $key['uuid'], $origin
        );


    //--------------------------------------------------
    // Initial state
    //--------------------------------------------------

    echo "\n=== Initial state ===\n\n";

    check($get() === [], 'New key has no origins');

    check(
        getState($pdo, $key) === [
            'version' => 1,
            'queue' => 1,
            'audit' => 1,
        ],
        'Correct initial synchronization and audit state'
    );


    //--------------------------------------------------
    // Add and normalize origins
    //--------------------------------------------------

    echo "\n=== Add and normalize origins ===\n\n";

    $before = getState($pdo, $key);

    check(
        $add('HTTPS://Example.COM:443/') === [
            'https://example.com',
        ],
        'Origin added and normalized'
    );

    checkMutation(
        $pdo, $key, $before, $account, $owner,
        'api_key.origin_added',
        'https://example.com'
    );

    $before = getState($pdo, $key);

    check(
        $add('https://EXAMPLE.com') === [
            'https://example.com',
        ],
        'Duplicate normalized origin is a no-op'
    );

    check(
        getState($pdo, $key) === $before,
        'Duplicate does not change synchronization or audit'
    );


    //--------------------------------------------------
    // Add development presets
    //--------------------------------------------------

    echo "\n=== Development presets ===\n\n";

    foreach ([
        'https://sandcastle.cesium.com',
        'http://localhost:5173',
        'http://localhost:8080',
        'http://localhost:3000',
    ] as $origin) {

        $before = getState($pdo, $key);

        check(
            in_array($origin, $add($origin), true),
            "Added {$origin}"
        );

        checkMutation(
            $pdo, $key, $before, $account, $owner,
            'api_key.origin_added',
            $origin
        );
    }

    $origins = $get();
    $sorted = $origins;

    sort($sorted, SORT_STRING);

    check(
        $origins === $sorted,
        'Origins returned in canonical order'
    );


    //--------------------------------------------------
    // Reject invalid input
    //--------------------------------------------------

    echo "\n=== Invalid input ===\n\n";

    $before = getState($pdo, $key);
    $beforeOrigins = $get();

    foreach ([
        '*',
        'null',
        'http://example.com',
        'https://example.com/viewer',
        'https://*.example.com',
        'http://localhost:65536',
    ] as $origin) {

        expectException(
            fn() => $add($origin),
            InvalidArgumentException::class,
            "Reject invalid origin {$origin}"
        );
    }

    expectException(
        fn() => $remove('*'),
        InvalidArgumentException::class,
        'Reject invalid removal origin'
    );

    check(
        getState($pdo, $key) === $before
        && $get() === $beforeOrigins,
        'Invalid requests do not change state'
    );


    //--------------------------------------------------
    // Origin quota
    //--------------------------------------------------

    echo "\n=== Origin quota ===\n\n";

    $index = 1;

    while (count($get()) < $maxOrigins) {

        $origin = "https://quota-{$index}.example.com";

        check(
            in_array($origin, $add($origin), true),
            "Quota slot {$index} filled"
        );

        $index++;
    }

    check(
        count($get()) === $maxOrigins,
        'Exact origin quota reached'
    );

    $before = getState($pdo, $key);

    expectException(
        fn() => $add('https://overflow.example.com'),
        DomainException::class,
        'Reject origin quota overflow',
        'API key origin quota exceeded.'
    );

    check(
        count($add('https://example.com')) === $maxOrigins,
        'Duplicate allowed at quota limit'
    );

    check(
        getState($pdo, $key) === $before,
        'Quota rejection and duplicate leave state unchanged'
    );


    //--------------------------------------------------
    // Remove origins and reuse quota
    //--------------------------------------------------

    echo "\n=== Remove origins ===\n\n";

    $before = getState($pdo, $key);

    check(
        !in_array(
            'https://example.com',
            $remove('HTTPS://EXAMPLE.COM:443/'),
            true
        ),
        'Remove normalized origin'
    );

    checkMutation(
        $pdo, $key, $before, $account, $owner,
        'api_key.origin_removed',
        'https://example.com'
    );

    $before = getState($pdo, $key);

    $remove('https://example.com');

    check(
        getState($pdo, $key) === $before,
        'Missing origin removal is a no-op'
    );

    check(
        count($add('https://replacement.example.com'))
            === $maxOrigins,
        'Removed quota slot can be reused'
    );


    //--------------------------------------------------
    // Authorization and account isolation
    //--------------------------------------------------

    echo "\n=== Authorization ===\n\n";

    $before = getState($pdo, $orgKey);

    foreach ([
        $editor => 'Editor',
        $viewer => 'Viewer',
        $orgOwner => 'Owner',
    ] as $id => $role) {

        check(
            ApiKeyAccessService::getOrigins(
                $pdo, $id, $org, '1', $orgKey['uuid']
            ) === [],
            "{$role} can read origins"
        );
    }

    foreach ([
        $editor => 'Editor',
        $viewer => 'Viewer',
        $outsider => 'Outsider',
        $owner => 'Foreign account owner',
    ] as $id => $role) {

        foreach (['addOrigin', 'removeOrigin'] as $method) {

            expectException(
                fn() => ApiKeyAccessService::$method(
                    $pdo, $id, $org, '1',
                    $orgKey['uuid'],
                    'https://example.com'
                ),
                DomainException::class,
                "{$role} denied {$method}",
                'Account access denied.'
            );
        }
    }

    expectException(
        fn() => ApiKeyAccessService::getOrigins(
            $pdo, $outsider, $org, '1', $orgKey['uuid']
        ),
        DomainException::class,
        'Outsider cannot read origins',
        'Account access denied.'
    );

    foreach ([
        'getOrigins',
        'addOrigin',
        'removeOrigin',
    ] as $method) {

        $args = [
            $pdo, $owner, $account, '1', $orgKey['uuid'],
        ];

        if ($method !== 'getOrigins') {
            $args[] = 'https://example.com';
        }

        expectException(
            fn() => ApiKeyAccessService::$method(...$args),
            DomainException::class,
            "Foreign API key denied {$method}",
            'API key not found.'
        );
    }

    expectException(
        fn() => ApiKeyAccessService::getOrigins(
            $pdo, $owner, $account, '0', $key['uuid']
        ),
        DomainException::class,
        'Stale session denied',
        'Account access denied.'
    );

    check(
        getState($pdo, $orgKey) === $before,
        'Unauthorized requests leave foreign key unchanged'
    );


    //--------------------------------------------------
    // Expired subscription
    //--------------------------------------------------

    echo "\n=== Expired subscription ===\n\n";

    execute(
        $pdo,
        'UPDATE account_subscriptions
         SET current_period_start =
                UTC_TIMESTAMP() - INTERVAL 30 DAY,
             current_period_end =
                UTC_TIMESTAMP() - INTERVAL 1 DAY
         WHERE account_id = ?',
        [$account]
    );

    $before = getState($pdo, $key);

    expectException(
        fn() => $add('https://expired.example.com'),
        DomainException::class,
        'Expired subscription cannot add origins',
        'API access denied.'
    );

    $add('http://localhost:5173');

    check(
        getState($pdo, $key) === $before,
        'Duplicate allowed without valid subscription'
    );

    check(
        count($get()) === $maxOrigins,
        'Expired subscription can read origins'
    );

    check(
        !in_array(
            'http://localhost:5173',
            $remove('http://localhost:5173'),
            true
        ),
        'Expired subscription can remove origins'
    );

    checkMutation(
        $pdo, $key, $before, $account, $owner,
        'api_key.origin_removed',
        'http://localhost:5173'
    );


    //--------------------------------------------------
    // FREE subscription
    //--------------------------------------------------

    echo "\n=== FREE subscription ===\n\n";

    execute(
        $pdo,
        "UPDATE account_subscriptions
         SET subscription_plan_id = ?,
             status = 'free'
         WHERE account_id = ?",
        [(int) $plans['FREE'], $account]
    );

    expectException(
        fn() => $add('https://free.example.com'),
        DomainException::class,
        'FREE subscription cannot add origins',
        'API access denied.'
    );

    check(
        !in_array(
            'http://localhost:8080',
            $remove('http://localhost:8080'),
            true
        ),
        'FREE subscription can remove existing origins'
    );


    //--------------------------------------------------
    // Restore DATA subscription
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
        [(int) $plans['DATA'], $account]
    );


    //--------------------------------------------------
    // Inactive API key
    //--------------------------------------------------

    echo "\n=== Inactive API key ===\n\n";

    ApiKeyService::deactivate(
        $pdo, $owner, $account, '1', $key['uuid']
    );

    check(
        in_array(
            'https://inactive.example.com',
            $add('https://inactive.example.com'),
            true
        ),
        'Inactive key can add origins'
    );

    check(
        !in_array(
            'https://inactive.example.com',
            $remove('https://inactive.example.com'),
            true
        ),
        'Inactive key can remove origins'
    );

    ApiKeyService::reactivate(
        $pdo, $owner, $account, '1', $key['uuid']
    );


    //--------------------------------------------------
    // Expired API key
    //--------------------------------------------------

    echo "\n=== Expired API key ===\n\n";

    execute(
        $pdo,
        'UPDATE api_keys
         SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 DAY
         WHERE id = ? AND account_id = ?',
        [$key['id'], $account]
    );

    $before = getState($pdo, $key);

    expectException(
        fn() => $add('https://expired-key.example.com'),
        DomainException::class,
        'Expired key cannot add origins',
        'Expired API keys cannot receive additional access rights.'
    );

    check(
        getState($pdo, $key) === $before,
        'Expired key rejection leaves state unchanged'
    );

    check(
        !in_array(
            'http://localhost:3000',
            $remove('http://localhost:3000'),
            true
        ),
        'Expired key can remove origins'
    );

    execute(
        $pdo,
        'UPDATE api_keys
         SET expires_at = NULL
         WHERE id = ? AND account_id = ?',
        [$key['id'], $account]
    );


    //--------------------------------------------------
    // Remove all remaining origins
    //--------------------------------------------------

    echo "\n=== Remove last origin ===\n\n";

    foreach ($get() as $origin) {
        $remove($origin);
    }

    check(
        $get() === [],
        'All origins removed'
    );

    check(
        scalar(
            $pdo,
            'SELECT status FROM api_keys WHERE id = ?',
            [$key['id']]
        ) === 'active',
        'Removing last origin preserves key status'
    );


    //--------------------------------------------------
    // Revoked API key
    //--------------------------------------------------

    echo "\n=== Revoked API key ===\n\n";

    $add('https://sandcastle.cesium.com');

    ApiKeyService::revoke(
        $pdo, $owner, $account, '1', $key['uuid']
    );

    $before = getState($pdo, $key);
    $beforeOrigins = $get();

    foreach ([
        'https://sandcastle.cesium.com',
        'https://new.example.com',
    ] as $origin) {

        expectException(
            fn() => $add($origin),
            DomainException::class,
            "Revoked key cannot add {$origin}",
            'Revoked API keys cannot be modified.'
        );

        expectException(
            fn() => $remove($origin),
            DomainException::class,
            "Revoked key cannot remove {$origin}",
            'Revoked API keys cannot be modified.'
        );
    }

    check(
        $get() === ['https://sandcastle.cesium.com'],
        'Revoked key origins remain readable'
    );

    check(
        getState($pdo, $key) === $before
        && $get() === $beforeOrigins,
        'Revoked key remains unchanged'
    );


    //--------------------------------------------------
    // Final synchronization consistency
    //--------------------------------------------------

    echo "\n=== Synchronization consistency ===\n\n";

    $state = getState($pdo, $key);

    check(
        $state['version'] === $state['queue'],
        'Exactly one queue entry per synchronization version'
    );

    check(
        (int) scalar(
            $pdo,
            'SELECT synced_version FROM api_keys WHERE id = ?',
            [$key['id']]
        ) === 0,
        'No external synchronization performed'
    );

} catch (Throwable $exception) {

    $failed++;

    echo "\n[ERROR] "
        . get_class($exception)
        . ': '
        . $exception->getMessage()
        . "\n";

} finally {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    echo "\nTemporary test transaction rolled back.\n";
}


//--------------------------------------------------
// Verify rollback of temporary records
//--------------------------------------------------

echo "\n=== Fixture cleanup ===\n\n";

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

    foreach ($ids as $id) {

        $remaining += (int) scalar(
            $pdo,
            "SELECT COUNT(*) FROM {$table}
             WHERE {$column} = ?",
            [$id]
        );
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
echo "API Key Access Service - Origin Tests\n";
echo "==================================================\n";

echo "Passed:            {$passed}\n";
echo "Failed:            {$failed}\n";
echo "Total:             " . ($passed + $failed) . "\n";
echo "Remaining records: {$remainingRecords}\n";

echo "==================================================\n\n";

exit(
    $failed === 0 && $remainingRecords === 0
        ? 0
        : 1
);