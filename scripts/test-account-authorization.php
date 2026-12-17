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

$userUuids = [];
$accountUuids = [];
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

//--------------------------------------------------
// Create temporary test user
//--------------------------------------------------

function createTestUser(
    PDO $pdo,
    string $status = 'active',
    bool $verified = true
): int {
    global $userUuids;

    $uuid = Uuid::v4();

    $statement = $pdo->prepare("
        INSERT INTO users (
            uuid,
            email,
            display_name,
            status,
            email_verified_at,
            session_version
        )
        VALUES (
            ?, ?, ?, ?, ?, 1
        )
    ");

    $statement->execute([
        $uuid,
        $uuid . '@example.invalid',
        'Authorization test user',
        $status,
        $verified ? gmdate('Y-m-d H:i:s') : null,
    ]);

    $userUuids[] = $uuid;

    return (int) $pdo->lastInsertId();
}

//--------------------------------------------------
// Create temporary test account
//--------------------------------------------------

function createTestAccount(
    PDO $pdo,
    string $status = 'active',
    string $accountType = 'organization'
): int {
    global $accountUuids, $accountIds;

    $uuid = Uuid::v4();

    $statement = $pdo->prepare("
        INSERT INTO accounts (
            uuid,
            name,
            account_type,
            status
        )
        VALUES (?, ?, ?, ?)
    ");

    $statement->execute([
        $uuid,
        'Authorization test account',
        $accountType,
        $status,
    ]);

    $accountId = (int) $pdo->lastInsertId();

    $accountUuids[] = $uuid;
    $accountIds[] = $accountId;

    return $accountId;
}

//--------------------------------------------------
// Create temporary account membership
//--------------------------------------------------

function createMembership(
    PDO $pdo,
    int $accountId,
    int $userId,
    string $role
): void {
    $statement = $pdo->prepare("
        INSERT INTO account_members (
            account_id,
            user_id,
            role
        )
        VALUES (?, ?, ?)
    ");

    $statement->execute([
        $accountId,
        $userId,
        $role,
    ]);
}

//--------------------------------------------------
// Display test header
//--------------------------------------------------

echo "\n";
echo "==================================================\n";
echo "3DTilesNederland - Account Authorization Tests\n";
echo "==================================================\n\n";

echo "Environment: LOCAL\n\n";

//--------------------------------------------------
// Test transaction requirement
//--------------------------------------------------

expectException(
    fn() => AccountAuthorization::requireMember(
        $pdo, 1, 1, true
    ),
    LogicException::class,
    'Member locking requires an active transaction'
);

expectException(
    fn() => AccountAuthorization::requireOwner(
        $pdo, 1, 1, true
    ),
    LogicException::class,
    'Owner locking requires an active transaction'
);

//--------------------------------------------------
// Start temporary test transaction
//--------------------------------------------------

try {
    $pdo->beginTransaction();

    //--------------------------------------------------
    // Create test users
    //--------------------------------------------------

    $ownerId = createTestUser($pdo);
    $editorId = createTestUser($pdo);
    $viewerId = createTestUser($pdo);
    $outsiderId = createTestUser($pdo);

    $pendingId = createTestUser(
        $pdo, 'pending', false
    );

    $unverifiedId = createTestUser(
        $pdo, 'active', false
    );

    $suspendedUserId = createTestUser(
        $pdo, 'suspended'
    );

    $deletedUserId = createTestUser(
        $pdo, 'deleted'
    );

    //--------------------------------------------------
    // Create test accounts
    //--------------------------------------------------

    $accountId = createTestAccount($pdo);

    $suspendedAccountId = createTestAccount(
        $pdo, 'suspended'
    );

    $deletedAccountId = createTestAccount(
        $pdo, 'deleted'
    );

    $personalAccountId = createTestAccount(
        $pdo, 'active', 'personal'
    );

    //--------------------------------------------------
    // Create account memberships
    //--------------------------------------------------

    createMembership(
        $pdo, $accountId, $ownerId, 'owner'
    );

    createMembership(
        $pdo, $accountId, $editorId, 'editor'
    );

    createMembership(
        $pdo, $accountId, $viewerId, 'viewer'
    );

    createMembership(
        $pdo, $accountId, $pendingId, 'viewer'
    );

    createMembership(
        $pdo, $accountId, $unverifiedId, 'viewer'
    );

    createMembership(
        $pdo, $accountId, $suspendedUserId, 'viewer'
    );

    createMembership(
        $pdo, $accountId, $deletedUserId, 'viewer'
    );

    createMembership(
        $pdo, $suspendedAccountId, $ownerId, 'owner'
    );

    createMembership(
        $pdo, $deletedAccountId, $ownerId, 'owner'
    );

    createMembership(
        $pdo, $personalAccountId, $ownerId, 'owner'
    );

    //--------------------------------------------------
    // Validate authorized members
    //--------------------------------------------------

    $account = AccountAuthorization::requireMember(
        $pdo, $ownerId, $accountId
    );

    check(
        $account['role'] === 'owner',
        'Active owner accepted as member'
    );

    check(
        $account['id'] === $accountId,
        'Correct account ID returned'
    );

    check(
        $account['account_type'] === 'organization',
        'Organization account type returned'
    );

    check(
        array_keys($account) === [
            'id',
            'uuid',
            'name',
            'account_type',
            'status',
            'role',
        ],
        'Authorized account contains expected fields'
    );

    $account = AccountAuthorization::requireMember(
        $pdo, $editorId, $accountId
    );

    check(
        $account['role'] === 'editor',
        'Active editor accepted as member'
    );

    $account = AccountAuthorization::requireMember(
        $pdo, $viewerId, $accountId
    );

    check(
        $account['role'] === 'viewer',
        'Active viewer accepted as member'
    );

    //--------------------------------------------------
    // Validate owner permissions
    //--------------------------------------------------

    $account = AccountAuthorization::requireOwner(
        $pdo, $ownerId, $accountId
    );

    check(
        $account['role'] === 'owner',
        'Active owner accepted as owner'
    );

    expectException(
        fn() => AccountAuthorization::requireOwner(
            $pdo, $editorId, $accountId
        ),
        DomainException::class,
        'Editor denied owner permissions'
    );

    expectException(
        fn() => AccountAuthorization::requireOwner(
            $pdo, $viewerId, $accountId
        ),
        DomainException::class,
        'Viewer denied owner permissions'
    );

    //--------------------------------------------------
    // Validate personal account access
    //--------------------------------------------------

    $account = AccountAuthorization::requireOwner(
        $pdo, $ownerId, $personalAccountId
    );

    check(
        $account['account_type'] === 'personal',
        'Personal account owner accepted'
    );

    expectException(
        fn() => AccountAuthorization::requireMember(
            $pdo, $editorId, $personalAccountId
        ),
        DomainException::class,
        'Membership does not grant cross-account access'
    );

    //--------------------------------------------------
    // Reject missing memberships
    //--------------------------------------------------

    expectException(
        fn() => AccountAuthorization::requireMember(
            $pdo, $outsiderId, $accountId
        ),
        DomainException::class,
        'Non-member denied account access'
    );

    expectException(
        fn() => AccountAuthorization::requireOwner(
            $pdo, $outsiderId, $accountId
        ),
        DomainException::class,
        'Non-member denied owner permissions'
    );

    //--------------------------------------------------
    // Reject non-existing users and accounts
    //--------------------------------------------------

    $missingUserId = (int) $pdo->query(
        'SELECT COALESCE(MAX(id), 0) + 1 FROM users'
    )->fetchColumn();

    $missingAccountId = (int) $pdo->query(
        'SELECT COALESCE(MAX(id), 0) + 1 FROM accounts'
    )->fetchColumn();

    expectException(
        fn() => AccountAuthorization::requireMember(
            $pdo, $missingUserId, $accountId
        ),
        DomainException::class,
        'Non-existing user rejected'
    );

    expectException(
        fn() => AccountAuthorization::requireMember(
            $pdo, $ownerId, $missingAccountId
        ),
        DomainException::class,
        'Non-existing account rejected'
    );

    //--------------------------------------------------
    // Reject unauthorized user statuses
    //--------------------------------------------------

    foreach ([
        'Pending user' => $pendingId,
        'Unverified user' => $unverifiedId,
        'Suspended user' => $suspendedUserId,
        'Deleted user' => $deletedUserId,
    ] as $label => $userId) {
        expectException(
            fn() => AccountAuthorization::requireMember(
                $pdo, $userId, $accountId
            ),
            DomainException::class,
            "{$label} rejected"
        );
    }

    //--------------------------------------------------
    // Reject unauthorized account statuses
    //--------------------------------------------------

    expectException(
        fn() => AccountAuthorization::requireOwner(
            $pdo, $ownerId, $suspendedAccountId
        ),
        DomainException::class,
        'Suspended account rejected'
    );

    expectException(
        fn() => AccountAuthorization::requireOwner(
            $pdo, $ownerId, $deletedAccountId
        ),
        DomainException::class,
        'Deleted account rejected'
    );

    //--------------------------------------------------
    // Validate session version
    //--------------------------------------------------

    $account = AccountAuthorization::requireOwner(
        $pdo, $ownerId, $accountId, false, '1'
    );

    check(
        $account['role'] === 'owner',
        'Current session version accepted'
    );

    expectException(
        fn() => AccountAuthorization::requireOwner(
            $pdo, $ownerId, $accountId, false, '0'
        ),
        DomainException::class,
        'Invalid session version rejected'
    );

    //--------------------------------------------------
    // Validate input parameters
    //--------------------------------------------------

    expectException(
        fn() => AccountAuthorization::requireMember(
            $pdo, 0, $accountId
        ),
        InvalidArgumentException::class,
        'Zero user ID rejected'
    );

    expectException(
        fn() => AccountAuthorization::requireMember(
            $pdo, -1, $accountId
        ),
        InvalidArgumentException::class,
        'Negative user ID rejected'
    );

    expectException(
        fn() => AccountAuthorization::requireMember(
            $pdo, $ownerId, 0
        ),
        InvalidArgumentException::class,
        'Zero account ID rejected'
    );

    expectException(
        fn() => AccountAuthorization::requireMember(
            $pdo, $ownerId, -1
        ),
        InvalidArgumentException::class,
        'Negative account ID rejected'
    );

    //--------------------------------------------------
    // Validate transactional authorization
    //--------------------------------------------------

    $account = AccountAuthorization::requireMember(
        $pdo, $editorId, $accountId, true, '1'
    );

    check(
        $account['role'] === 'editor',
        'Transactional member authorization accepted'
    );

    $account = AccountAuthorization::requireOwner(
        $pdo, $ownerId, $accountId, true, '1'
    );

    check(
        $account['role'] === 'owner',
        'Transactional owner authorization accepted'
    );

    expectException(
        fn() => AccountAuthorization::requireOwner(
            $pdo, $editorId, $accountId, true, '1'
        ),
        DomainException::class,
        'Transactional owner check rejects editor'
    );

    //--------------------------------------------------
    // Simulate session invalidation
    //--------------------------------------------------

    $statement = $pdo->prepare("
        UPDATE users
        SET session_version = session_version + 1
        WHERE id = ?
    ");

    $statement->execute([$ownerId]);

    expectException(
        fn() => AccountAuthorization::requireOwner(
            $pdo, $ownerId, $accountId, true, '1'
        ),
        DomainException::class,
        'Previous session rejected after version increment'
    );

    $account = AccountAuthorization::requireOwner(
        $pdo, $ownerId, $accountId, true, '2'
    );

    check(
        $account['role'] === 'owner',
        'Updated session version accepted'
    );

    //--------------------------------------------------
    // Simulate account role change
    //--------------------------------------------------

    $statement = $pdo->prepare("
        UPDATE account_members
        SET role = 'viewer'
        WHERE account_id = ?
          AND user_id = ?
    ");

    $statement->execute([
        $accountId,
        $ownerId,
    ]);

    expectException(
        fn() => AccountAuthorization::requireOwner(
            $pdo, $ownerId, $accountId, true, '2'
        ),
        DomainException::class,
        'Owner permissions rejected after role change'
    );

    $account = AccountAuthorization::requireMember(
        $pdo, $ownerId, $accountId, true, '2'
    );

    check(
        $account['role'] === 'viewer',
        'Updated membership role returned'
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
// Verify rollback of temporary users
//--------------------------------------------------

$remainingUsers = 0;

$statement = $pdo->prepare("
    SELECT COUNT(*)
    FROM users
    WHERE uuid = ?
");

foreach ($userUuids as $uuid) {
    $statement->execute([$uuid]);

    $remainingUsers += (int) $statement->fetchColumn();
}

check(
    $remainingUsers === 0,
    'Rollback removed all temporary users'
);

//--------------------------------------------------
// Verify rollback of temporary accounts
//--------------------------------------------------

$remainingAccounts = 0;

$statement = $pdo->prepare("
    SELECT COUNT(*)
    FROM accounts
    WHERE uuid = ?
");

foreach ($accountUuids as $uuid) {
    $statement->execute([$uuid]);

    $remainingAccounts += (int) $statement->fetchColumn();
}

check(
    $remainingAccounts === 0,
    'Rollback removed all temporary accounts'
);

//--------------------------------------------------
// Verify rollback of temporary memberships
//--------------------------------------------------

$remainingMemberships = 0;

$statement = $pdo->prepare("
    SELECT COUNT(*)
    FROM account_members
    WHERE account_id = ?
");

foreach ($accountIds as $accountId) {
    $statement->execute([$accountId]);

    $remainingMemberships +=
        (int) $statement->fetchColumn();
}

check(
    $remainingMemberships === 0,
    'Rollback removed all temporary memberships'
);

//--------------------------------------------------
// Display test summary
//--------------------------------------------------

echo "\n";
echo "==================================================\n";
echo "Test summary\n";
echo "==================================================\n";

echo "Passed:             {$passed}\n";
echo "Failed:             {$failed}\n";
echo "Total:              " . ($passed + $failed) . "\n";
echo "Temporary users:    " . count($userUuids) . "\n";
echo "Temporary accounts: " . count($accountUuids) . "\n";
echo "Remaining records:  " . (
    $remainingUsers
    + $remainingAccounts
    + $remainingMemberships
) . "\n";

echo "==================================================\n\n";

exit($failed === 0 ? 0 : 1);
