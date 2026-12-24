<?php

declare(strict_types=1);

require_once __DIR__ . '/../../lib/ApiResponse.php';
require_once __DIR__ . '/../../lib/TestAccountRuntime.php';
require_once __DIR__ . '/../../lib/ApiRequest.php';

try {
    require_once __DIR__ . '/../../lib/AuthSession.php';
    require_once __DIR__ . '/../../lib/AuditLog.php';

    ApiRequest::requireMethod('POST');
    CsrfProtection::requireValid();

    if (!TestAccountRuntime::allowed()) {
        ApiResponse::error('LOGOUT_UNAVAILABLE', 'Logout is not available yet.', 503);
    }

    //--------------------------------------------------
    // Resolve the authenticated user and destroy session
    //--------------------------------------------------

    try {
        $pdo = database_pdo();
        $user = AuthSession::current($pdo);
    } finally {
        AuthSession::destroy();
    }

    //--------------------------------------------------
    // Audit only authenticated logouts
    //--------------------------------------------------

    if ($user !== null) {
        AuditLog::write(
            eventType: 'auth.logout',
            userId: (int) $user['id'],
            entityType: 'user',
            entityUuid: $user['uuid'],
            pdo: $pdo
        );
    }

    ApiResponse::success(['message' => 'Logged out successfully.']);
} catch (Throwable $e) {
    error_log('Logout processing failed.');
    ApiResponse::error('INTERNAL_ERROR', 'An internal error occurred.', 500);
}
