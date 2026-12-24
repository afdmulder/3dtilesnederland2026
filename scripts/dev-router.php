<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland Local Development Router
 *
 ************************************************************************/

require_once __DIR__ . '/../lib/ApiResponse.php';


if (PHP_SAPI !== 'cli-server') {

    ApiResponse::error(
        'FORBIDDEN',
        'Development server only.',
        403
    );
}


//--------------------------------------------------
// Resolve request path
//--------------------------------------------------

$path = parse_url(
    $_SERVER['REQUEST_URI'] ?? '/',
    PHP_URL_PATH
);


//--------------------------------------------------
// Allowed development endpoints
//--------------------------------------------------

$routes = [

    '/api/billing/account.php' => __DIR__ . '/../api/billing/account.php',

    '/api/billing/notification.php' =>
        __DIR__ . '/../api/billing/notification.php',

    '/api/account/csrf.php' =>
        __DIR__ . '/../api/account/csrf.php',

    '/api/account/register.php' =>
        __DIR__ . '/../api/account/register.php',

    '/api/account/verify-email.php' =>
        __DIR__ . '/../api/account/verify-email.php',

    '/api/account/resend-verification.php' =>
        __DIR__ . '/../api/account/resend-verification.php',

    '/api/account/login.php' =>
        __DIR__ . '/../api/account/login.php',

    '/api/account/logout.php' =>
        __DIR__ . '/../api/account/logout.php',

    '/api/account/me.php' =>
        __DIR__ . '/../api/account/me.php',

    '/api/account/forgot-password.php' =>
        __DIR__ . '/../api/account/forgot-password.php',

    '/api/account/google-login.php' => __DIR__ . '/../api/account/google-login.php',
    '/api/account/google-callback.php' => __DIR__ . '/../api/account/google-callback.php',
    '/api/account/google-link.php' => __DIR__ . '/../api/account/google-link.php',

    '/api/account/reset-password.php' =>
        __DIR__ . '/../api/account/reset-password.php',

    '/api/keys/list.php' =>
        __DIR__ . '/../api/keys/list.php',

    '/api/keys/detail.php' =>
        __DIR__ . '/../api/keys/detail.php',

    '/api/keys/create.php' =>
        __DIR__ . '/../api/keys/create.php',

    '/api/keys/update.php' =>
        __DIR__ . '/../api/keys/update.php',

    '/api/keys/deactivate.php' =>
        __DIR__ . '/../api/keys/deactivate.php',

    '/api/keys/reactivate.php' =>
        __DIR__ . '/../api/keys/reactivate.php',

    '/api/keys/revoke.php' =>
        __DIR__ . '/../api/keys/revoke.php',
    '/api/keys/origins/list.php' =>
        __DIR__ . '/../api/keys/origins/list.php',
    '/api/keys/origins/add.php' =>
        __DIR__ . '/../api/keys/origins/add.php',
    '/api/keys/origins/remove.php' =>
        __DIR__ . '/../api/keys/origins/remove.php',
    '/api/keys/datasets/list.php' =>
        __DIR__ . '/../api/keys/datasets/list.php',
    '/api/keys/datasets/add.php' =>
        __DIR__ . '/../api/keys/datasets/add.php',
    '/api/keys/datasets/remove.php' =>
        __DIR__ . '/../api/keys/datasets/remove.php',
];

//--------------------------------------------------
// Reject unknown routes
//--------------------------------------------------

if (
    !is_string($path) ||
    !isset($routes[$path])
) {

    ApiResponse::error(
        'NOT_FOUND',
        'Endpoint not found.',
        404
    );
}


//--------------------------------------------------
// Execute endpoint
//--------------------------------------------------

require $routes[$path];
