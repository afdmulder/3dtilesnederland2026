<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/AuthSession.php';

//--------------------------------------------------
// LOCAL environment only
//--------------------------------------------------

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'local') {
    throw new RuntimeException('LOCAL CLI testing only.');
}

//--------------------------------------------------
// Initialize isolated session
//--------------------------------------------------

$dir = sys_get_temp_dir() . '/3dtiles-timeout-' .
    bin2hex(random_bytes(8));

if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot create session directory.');
}

//--------------------------------------------------
// Configure isolated session storage for this test
//--------------------------------------------------

ini_set('session.save_handler', 'files');

if (!putenv('SESSION_SAVE_PATH=' . $dir)) {
    throw new RuntimeException('Cannot configure test session directory.');
}

$results = [];

try {

    $pdo = database_pdo();

    //--------------------------------------------------
    // Retrieve active test user
    //--------------------------------------------------

    $stmt = $pdo->prepare(
        'SELECT * FROM users WHERE id = ?'
    );

    $stmt->execute([7]);

    $user = $stmt->fetch();

    if (!$user || $user['status'] !== 'active') {
        throw new RuntimeException('Active test user not found.');
    }

    //--------------------------------------------------
    // Test valid session
    //--------------------------------------------------

    AuthSession::establish($user);

    $results['Valid session accepted'] =
        AuthSession::current($pdo) !== null;

    //--------------------------------------------------
    // Test idle timeout
    //--------------------------------------------------

    AuthSession::establish($user);

    $oldCsrf = CsrfProtection::token();

    $_SESSION['auth']['last_seen_at'] =
        time() - SESSION_IDLE_TIMEOUT - 1;

    $results['Idle timeout rejected'] =
        AuthSession::current($pdo) === null;

    $results['Idle authentication cleared'] =
        !isset($_SESSION['auth']);

    $results['Idle CSRF rotated'] =
        CsrfProtection::token() !== $oldCsrf;

    //--------------------------------------------------
    // Test absolute timeout
    //--------------------------------------------------

    AuthSession::establish($user);

    $oldCsrf = CsrfProtection::token();

    $_SESSION['auth']['created_at'] =
        time() - SESSION_ABSOLUTE_TIMEOUT - 1;

    $_SESSION['auth']['last_seen_at'] = time();

    $results['Absolute timeout rejected'] =
        AuthSession::current($pdo) === null;

    $results['Absolute authentication cleared'] =
        !isset($_SESSION['auth']);

    $results['Absolute CSRF rotated'] =
        CsrfProtection::token() !== $oldCsrf;

    //--------------------------------------------------
    // Test activity refresh
    //--------------------------------------------------

    AuthSession::establish($user);

    $_SESSION['auth']['last_seen_at'] = time() - 60;

    $previousLastSeen =
        $_SESSION['auth']['last_seen_at'];

    $results['Active session accepted'] =
        AuthSession::current($pdo) !== null;

    $results['Last seen timestamp refreshed'] =
        $_SESSION['auth']['last_seen_at'] >
        $previousLastSeen;

} finally {

    //--------------------------------------------------
    // Clean up isolated test sessions
    //--------------------------------------------------

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        session_destroy();
    }

    foreach (glob($dir . '/sess_*') ?: [] as $file) {
        unlink($file);
    }

    rmdir($dir);
}

//--------------------------------------------------
// Display test results
//--------------------------------------------------

$failed = 0;

foreach ($results as $name => $passed) {

    echo $name . ': ' .
        ($passed ? 'OK' : 'FAILED') . PHP_EOL;

    if (!$passed) {
        $failed++;
    }
}

exit($failed === 0 ? 0 : 1);