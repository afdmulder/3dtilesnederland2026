<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland Session Configuration
 *
 ************************************************************************/

require_once __DIR__ . '/bootstrap.php';


/************************************************************************
 *
 * Session lifetime configuration
 *
 ************************************************************************/

const SESSION_IDLE_TIMEOUT = 3600;

const SESSION_ABSOLUTE_TIMEOUT = 86400;


/************************************************************************
 *
 * Start application session
 *
 ************************************************************************/

function start_app_session(): void {

    //--------------------------------------------------
    // Reuse active session
    //--------------------------------------------------

    if (session_status() === PHP_SESSION_ACTIVE) {

        return;
    }


    //--------------------------------------------------
    // Validate session availability
    //--------------------------------------------------

    if (session_status() === PHP_SESSION_DISABLED) {

        throw new RuntimeException(
            'PHP sessions are disabled.'
        );
    }

    if (headers_sent()) {

        throw new RuntimeException(
            'Cannot start session after headers were sent.'
        );
    }


    //--------------------------------------------------
    // Environment configuration
    //--------------------------------------------------

    $environment = getenv('APP_ENV');

    $sessionNames = [

        'local' => '3DTILESNL_LOCAL',

        'test'  => '3DTILESNL_TEST',

        'prod'  => '3DTILESNL_PROD'

    ];

    if (!isset($sessionNames[$environment])) {

        throw new RuntimeException(
            'Invalid session environment.'
        );
    }


    //--------------------------------------------------
    // Secure cookie configuration
    //--------------------------------------------------

    $isHttps =
        !empty($_SERVER['HTTPS']) &&
        strtolower((string) $_SERVER['HTTPS']) !== 'off';

    $secureCookie =
        $environment !== 'local' || $isHttps;

    //--------------------------------------------------
    // Environment-specific session storage
    //--------------------------------------------------

    $sessionSavePath = getenv('SESSION_SAVE_PATH');

    if (
        $sessionSavePath === false ||
        $sessionSavePath === '' ||
        !str_starts_with($sessionSavePath, '/') ||
        !is_dir($sessionSavePath) ||
        !is_writable($sessionSavePath)
    ) {

        throw new RuntimeException(
            'Invalid or unavailable session storage directory.'
        );
    }

    if (ini_get('session.save_handler') !== 'files') {

        throw new RuntimeException(
            'Unsupported session storage handler.'
        );
    }

    if (session_save_path($sessionSavePath) === false) {

        throw new RuntimeException(
            'Unable to configure session storage directory.'
        );
    }

    //--------------------------------------------------
    // PHP session security
    //--------------------------------------------------

    $settings = [

        'session.use_strict_mode' => '1',

        'session.use_only_cookies' => '1',

        'session.use_cookies' => '1',

        'session.use_trans_sid' => '0',

        'session.gc_maxlifetime' =>
            (string) SESSION_ABSOLUTE_TIMEOUT

    ];

    foreach ($settings as $name => $value) {

        if (ini_set($name, $value) === false) {

            throw new RuntimeException(
                'Unable to configure session: ' . $name
            );
        }
    }


    //--------------------------------------------------
    // Session name
    //--------------------------------------------------

    session_name(
        $sessionNames[$environment]
    );


    //--------------------------------------------------
    // Session cookie
    //--------------------------------------------------

    if (!session_set_cookie_params([

        'lifetime' => 0,

        'path' => '/',

        'domain' => '',

        'secure' => $secureCookie,

        'httponly' => true,

        'samesite' => 'Lax'

    ])) {

        throw new RuntimeException(
            'Unable to configure session cookie.'
        );
    }


    //--------------------------------------------------
    // Start session
    //--------------------------------------------------

    if (!session_start()) {

        throw new RuntimeException(
            'Unable to start application session.'
        );
    }
}