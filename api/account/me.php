<?php

declare(strict_types=1);

require_once __DIR__ . '/../../lib/ApiResponse.php';
require_once __DIR__ . '/../../lib/TestAccountRuntime.php';
require_once __DIR__ . '/../../lib/ApiRequest.php';

try {
    ApiRequest::requireMethod('GET');
    require_once __DIR__ . '/../../lib/AuthSession.php';

    if (!TestAccountRuntime::allowed()) {
        ApiResponse::error('ME_UNAVAILABLE', 'Account information is not available yet.', 503);
    }

    //--------------------------------------------------
    // Resolve and validate the authenticated session
    //--------------------------------------------------

    $user = AuthSession::current(database_pdo());
    session_write_close();

    if ($user === null) {
        ApiResponse::error('UNAUTHENTICATED', 'Authentication required.', 401);
    }

    //--------------------------------------------------
    // Return only explicitly permitted user fields
    //--------------------------------------------------

    ApiResponse::success([
        'user' => [
            'id' => (int) $user['id'],
            'uuid' => $user['uuid'],
            'email' => $user['email'],
            'display_name' => $user['display_name'],
        ],
    ]);
} catch (Throwable $e) {
    error_log('Account information processing failed.');
    ApiResponse::error('INTERNAL_ERROR', 'An internal error occurred.', 500);
}
