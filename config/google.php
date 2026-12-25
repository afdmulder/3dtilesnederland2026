<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/../lib/TestAccountRuntime.php';
function google_config(): array
{
    return TestAccountRuntime::googleConfig(
        getenv('APP_ENV'), PHP_SAPI,
        defined('TILES_TEST_ENTRYPOINT') && TILES_TEST_ENTRYPOINT === true,
        getenv('TEST_ACCOUNT_ENABLED'), (string)($_SERVER['HTTP_HOST'] ?? ''),
        getenv('GOOGLE_AUTH_ENABLED'), getenv('GOOGLE_CLIENT_ID'),
        getenv('GOOGLE_CLIENT_SECRET'), getenv('GOOGLE_REDIRECT_URI')
    );
}
