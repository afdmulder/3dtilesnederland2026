<?php
declare(strict_types=1);

// Private TEST CLI entrypoint. No public wrapper or automatic activation.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');
if ($argc > 2 || ($argc === 2 && $argv[1] !== '--check')) {
    fwrite(STDERR, "Use --check or no argument.\n");
    exit(1);
}
if (!putenv('MIGRATION_ENV=test')) exit(1);
define('TILES_TEST_KEY_SYNC_WORKER', true);
require __DIR__ . '/sync-api-keys.php';
