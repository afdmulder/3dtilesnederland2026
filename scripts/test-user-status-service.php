<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland User Status Service Tests
 *
 ************************************************************************/

if (PHP_SAPI !== 'cli') {
    exit(1);
}

putenv('MIGRATION_ENV=local');

require_once __DIR__ . '/../lib/RegistrationService.php';
require_once __DIR__ . '/../lib/EmailVerificationService.php';
require_once __DIR__ . '/../lib/UserStatusService.php';


//--------------------------------------------------
// Validate environment
//--------------------------------------------------

if (getenv('APP_ENV') !== 'local') {

    throw new RuntimeException('LOCAL only.');
}

$pdo = database_pdo();

$database = $pdo
    ->query('SELECT DATABASE()')
    ->fetchColumn();

if ($database !== 'u310942610_3dtiles_local') {

    throw new RuntimeException(
        'Unexpected database. LOCAL only.'
    );
}


//--------------------------------------------------
// Test helpers
//--------------------------------------------------

function check(bool $ok, string $label): void
{
    if (!$ok) {

        throw new RuntimeException(
            $label . ': FAILED'
        );
    }

    echo $label . ': OK' . PHP_EOL;
}


function expectException(
    callable $callback,
    string $exceptionClass,
    string $label
): void {

    try {

        $callback();

    } catch (Throwable $e) {

        if (!$e instanceof $exceptionClass) {
            throw $e;
        }

        check(true, $label);

        return;
    }

    check(false, $label);
}


function getUser(PDO $pdo, int $userId): array
{
    $statement = $pdo->prepare(
        'SELECT
            id,
            uuid,
            status,
            email_verified_at,
            session_version
         FROM users
         WHERE id = ?'
    );

    $statement->execute([$userId]);

    $user = $statement->fetch();

    if (!$user) {

        throw new RuntimeException(
            'Test user not found.'
        );
    }

    return $user;
}


function countAuditEvents(
    PDO $pdo,
    int $userId,
    string $eventType
): int {

    $statement = $pdo->prepare(
        'SELECT COUNT(*)
         FROM audit_log
         WHERE user_id = ?
           AND event_type = ?'
    );

    $statement->execute([
        $userId,
        $eventType
    ]);

    return (int)$statement->fetchColumn();
}


//--------------------------------------------------
// Execute tests
//--------------------------------------------------

try {

    //--------------------------------------------------
    // 01 - Transaction required
    //--------------------------------------------------

    expectException(
        fn() => UserStatusService::suspend($pdo, 1),
        LogicException::class,
        'Transaction required'
    );


    $pdo->beginTransaction();


    //--------------------------------------------------
    // 02 - Invalid user identifier
    //--------------------------------------------------

    expectException(
        fn() => UserStatusService::suspend($pdo, 0),
        InvalidArgumentException::class,
        'Invalid user identifier rejected'
    );


    //--------------------------------------------------
    // 03 - Unknown user
    //--------------------------------------------------

    $unknownId = PHP_INT_MAX;

    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM users WHERE id = ?'
    );

    $statement->execute([$unknownId]);

    if ((int)$statement->fetchColumn() !== 0) {

        throw new RuntimeException(
            'Unknown user test identifier already exists.'
        );
    }

    expectException(
        fn() => UserStatusService::suspend(
            $pdo,
            $unknownId
        ),
        DomainException::class,
        'Unknown user rejected'
    );


    //--------------------------------------------------
    // 04 - Create and verify temporary user
    //--------------------------------------------------

    $email =
        'user-status-' .
        bin2hex(random_bytes(8)) .
        '@example.invalid';

    $registration = RegistrationService::register(
        $pdo,
        [
            'email' => $email,
            'password' => 'Status-test-password-123!',
            'display_name' => 'User status test'
        ]
    );

    $userId = (int)$registration['user_id'];

    $verified = EmailVerificationService::verify(
        $pdo,
        $registration['verification_token']
    );

    $user = getUser($pdo, $userId);

    check(
        $verified &&
        $user['status'] === 'active' &&
        $user['email_verified_at'] !== null,
        'Active test user created'
    );

    $initialVersion = (int)$user['session_version'];


    //--------------------------------------------------
    // 05 - Suspend user
    //--------------------------------------------------

    check(
        UserStatusService::suspend($pdo, $userId),
        'User suspended'
    );


    //--------------------------------------------------
    // 06 - Verify suspended status
    //--------------------------------------------------

    $user = getUser($pdo, $userId);

    check(
        $user['status'] === 'suspended',
        'Suspended status confirmed'
    );


    //--------------------------------------------------
    // 07 - Verify session invalidation
    //--------------------------------------------------

    check(
        (int)$user['session_version'] ===
            $initialVersion + 1,
        'Session version incremented'
    );


    //--------------------------------------------------
    // 08 - Verify suspension audit event
    //--------------------------------------------------

    check(
        countAuditEvents(
            $pdo,
            $userId,
            'user.suspended'
        ) === 1,
        'Suspension audit event'
    );


    //--------------------------------------------------
    // 09 - Repeated suspension
    //--------------------------------------------------

    check(
        UserStatusService::suspend(
            $pdo,
            $userId
        ) === false,
        'Repeated suspension ignored'
    );


    //--------------------------------------------------
    // 10 - Verify unchanged session version
    //--------------------------------------------------

    $user = getUser($pdo, $userId);

    check(
        (int)$user['session_version'] ===
            $initialVersion + 1,
        'Repeated suspension preserves session version'
    );


    //--------------------------------------------------
    // 11 - Verify no duplicate suspension audit event
    //--------------------------------------------------

    check(
        countAuditEvents(
            $pdo,
            $userId,
            'user.suspended'
        ) === 1,
        'No duplicate suspension audit event'
    );


    //--------------------------------------------------
    // 12 - Reactivate user
    //--------------------------------------------------

    check(
        UserStatusService::reactivate(
            $pdo,
            $userId
        ),
        'User reactivated'
    );


    //--------------------------------------------------
    // 13 - Verify active status
    //--------------------------------------------------

    $user = getUser($pdo, $userId);

    check(
        $user['status'] === 'active',
        'Active status restored'
    );


    //--------------------------------------------------
    // 14 - Verify session version is not restored
    //--------------------------------------------------

    check(
        (int)$user['session_version'] ===
            $initialVersion + 1,
        'Reactivation preserves session version'
    );


    //--------------------------------------------------
    // 15 - Verify reactivation audit event
    //--------------------------------------------------

    check(
        countAuditEvents(
            $pdo,
            $userId,
            'user.reactivated'
        ) === 1,
        'Reactivation audit event'
    );


    //--------------------------------------------------
    // 16 - Repeated reactivation
    //--------------------------------------------------

    check(
        UserStatusService::reactivate(
            $pdo,
            $userId
        ) === false,
        'Repeated reactivation ignored'
    );


    //--------------------------------------------------
    // 17 - Verify no duplicate reactivation audit event
    //--------------------------------------------------

    check(
        countAuditEvents(
            $pdo,
            $userId,
            'user.reactivated'
        ) === 1,
        'No duplicate reactivation audit event'
    );


    //--------------------------------------------------
    // Create temporary user for invalid transitions
    //--------------------------------------------------

    $pendingRegistration = RegistrationService::register(
        $pdo,
        [
            'email' =>
                'user-status-pending-' .
                bin2hex(random_bytes(8)) .
                '@example.invalid',
            'password' => 'Status-test-password-123!',
            'display_name' => 'Pending status test'
        ]
    );

    $pendingUserId =
        (int)$pendingRegistration['user_id'];


    //--------------------------------------------------
    // 18 - Pending user suspension rejected
    //--------------------------------------------------

    expectException(
        fn() => UserStatusService::suspend(
            $pdo,
            $pendingUserId
        ),
        DomainException::class,
        'Pending user suspension rejected'
    );


    //--------------------------------------------------
    // 19 - Deleted user reactivation rejected
    //--------------------------------------------------

    $statement = $pdo->prepare(
        "UPDATE users
         SET status = 'deleted'
         WHERE id = ?"
    );

    $statement->execute([$pendingUserId]);

    expectException(
        fn() => UserStatusService::reactivate(
            $pdo,
            $pendingUserId
        ),
        DomainException::class,
        'Deleted user reactivation rejected'
    );


    //--------------------------------------------------
    // 20 - Unverified user reactivation rejected
    //--------------------------------------------------

    $statement = $pdo->prepare(
        "UPDATE users
         SET status = 'suspended'
         WHERE id = ?"
    );

    $statement->execute([$pendingUserId]);

    expectException(
        fn() => UserStatusService::reactivate(
            $pdo,
            $pendingUserId
        ),
        DomainException::class,
        'Unverified user reactivation rejected'
    );


    //--------------------------------------------------
    // Roll back all temporary database changes
    //--------------------------------------------------

    $pdo->rollBack();


    //--------------------------------------------------
    // 21 - Verify user rollback
    //--------------------------------------------------

    $statement = $pdo->prepare(
        'SELECT COUNT(*)
         FROM users
         WHERE id IN (?, ?)'
    );

    $statement->execute([
        $userId,
        $pendingUserId
    ]);

    check(
        (int)$statement->fetchColumn() === 0,
        'Rollback test users'
    );


    //--------------------------------------------------
    // 22 - Verify audit rollback
    //--------------------------------------------------

    $statement = $pdo->prepare(
        'SELECT COUNT(*)
         FROM audit_log
         WHERE user_id IN (?, ?)'
    );

    $statement->execute([
        $userId,
        $pendingUserId
    ]);

    check(
        (int)$statement->fetchColumn() === 0,
        'Rollback audit records'
    );


    echo PHP_EOL;
    echo 'User status service tests: OK' . PHP_EOL;

} finally {

    //--------------------------------------------------
    // Roll back on unexpected errors
    //--------------------------------------------------

    if ($pdo->inTransaction()) {

        $pdo->rollBack();
    }
}