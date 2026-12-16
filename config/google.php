<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
function google_config(): array
{
    if (getenv('APP_ENV') !== 'local' || PHP_SAPI !== 'cli-server' || getenv('GOOGLE_AUTH_ENABLED') !== 'true') {
        throw new DomainException('Google authentication unavailable.');
    }
    $id = getenv('GOOGLE_CLIENT_ID');
    $secret = getenv('GOOGLE_CLIENT_SECRET');
    $redirect = getenv('GOOGLE_REDIRECT_URI');
    if (!$id || !$secret || $redirect !== 'http://127.0.0.1:8080/api/account/google-callback.php') {
        throw new RuntimeException('Invalid Google configuration.');
    }
    return ['id'=>$id, 'secret'=>$secret, 'redirect'=>$redirect];
}
