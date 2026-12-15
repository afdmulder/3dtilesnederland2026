<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland CSRF Protection
 *
 ************************************************************************/

require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/ApiResponse.php';


final class CsrfProtection
{

    private const SESSION_KEY = 'csrf_token';


    /************************************************************************
     *
     * Get or generate CSRF token
     *
     ************************************************************************/

    public static function token(): string {

        start_app_session();

        if (
            !isset($_SESSION[self::SESSION_KEY]) ||
            !is_string($_SESSION[self::SESSION_KEY]) ||
            !preg_match(
                '/^[a-f0-9]{64}$/D',
                $_SESSION[self::SESSION_KEY]
            )
        ) {

            return self::rotate();
        }

        return $_SESSION[self::SESSION_KEY];
    }


    /************************************************************************
     *
     * Generate a new CSRF token
     *
     ************************************************************************/

    public static function rotate(): string {

        start_app_session();

        $token = bin2hex(
            random_bytes(32)
        );

        $_SESSION[self::SESSION_KEY] = $token;

        return $token;
    }


    /************************************************************************
     *
     * Validate CSRF token
     *
     ************************************************************************/

    public static function validate(
        ?string $token
    ): bool {

        start_app_session();

        $expectedToken =
            $_SESSION[self::SESSION_KEY] ?? null;

        if (
            !is_string($expectedToken) ||
            $token === null ||
            !preg_match('/^[a-f0-9]{64}$/D', $token)
        ) {

            return false;
        }

        return hash_equals(
            $expectedToken,
            $token
        );
    }


    /************************************************************************
     *
     * Require valid CSRF request header
     *
     ************************************************************************/

    public static function requireValid(): void {

        $token =
            $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;

        if (!self::validate($token)) {

            ApiResponse::error(
                'INVALID_CSRF_TOKEN',
                'Invalid or missing CSRF token.',
                403
            );
        }
    }


    /************************************************************************
     *
     * Remove CSRF token
     *
     ************************************************************************/

    public static function clear(): void {

        start_app_session();

        unset(
            $_SESSION[self::SESSION_KEY]
        );
    }
}