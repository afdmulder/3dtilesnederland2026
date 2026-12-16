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
        __DIR__ . '/../api/account/reset-password.php'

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
