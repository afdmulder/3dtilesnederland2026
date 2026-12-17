<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once __DIR__ . '/../lib/AuthSession.php';
if (getenv('APP_ENV') !== 'local') {
    throw new RuntimeException('LOCAL only.');
}

// Use isolated session files; never modify a real user session.
$dir = sys_get_temp_dir() . '/3dtiles-logout-' . bin2hex(random_bytes(12));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot create test session directory.');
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
    $token = AuthSession::establish(['id' => 1, 'session_version' => 1]);
    $id = session_id();
    session_write_close();
    $results['Session file created'] = is_file($dir . '/sess_' . $id);
    session_id($id);
    start_app_session();
    $results['Authentication present'] = isset($_SESSION['auth']);
    $results['CSRF present'] = CsrfProtection::validate($token);
    AuthSession::destroy();
    $results['Authentication cleared'] = !isset($_SESSION['auth']);
    $results['CSRF cleared'] = !isset($_SESSION['csrf_token']);
    $results['Session destroyed'] = session_status() !== PHP_SESSION_ACTIVE;
    clearstatcache(true, $dir . '/sess_' . $id);
    $results['Session file removed'] = !is_file($dir . '/sess_' . $id);
    session_id($id);
    start_app_session();
    $results['Old session ID rejected'] = session_id() !== $id;
    $results['Old authentication absent'] = !isset($_SESSION['auth']);
    $results['Old CSRF rejected'] = !CsrfProtection::validate($token);
    AuthSession::destroy();
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    foreach (glob($dir . '/sess_*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($dir);
}
foreach ($results as $name => $passed) {
    echo $name . ': ' . ($passed ? 'OK' : 'FAILED') . PHP_EOL;
}
exit(in_array(false, $results, true) ? 1 : 0);
