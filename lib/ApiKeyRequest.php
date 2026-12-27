<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland API Key Request
 *
 ************************************************************************/

require_once __DIR__ . '/ApiRequest.php';
require_once __DIR__ . '/ApiResponse.php';
require_once __DIR__ . '/AuthSession.php';
require_once __DIR__ . '/CsrfProtection.php';
require_once __DIR__ . '/ApiKeyWebRuntime.php';


final class ApiKeyRequest
{

    /************************************************************************
     *
     * Initialize and authenticate API key request
     *
     ************************************************************************/

    public static function initialize(
        string $method
    ): array {

        ApiRequest::requireMethod($method);


        //--------------------------------------------------
        // Restrict endpoints to LOCAL or the dedicated protected TEST entrypoint
        //--------------------------------------------------

        if (!ApiKeyWebRuntime::requestAllowed()) {

            ApiResponse::error(
                'API_KEYS_UNAVAILABLE',
                'API key management is not available yet.',
                503
            );
        }


        //--------------------------------------------------
        // Resolve authenticated user
        //--------------------------------------------------

        $pdo = database_pdo();
        if (!ApiKeyWebRuntime::databaseMatches(getenv('APP_ENV'),$pdo->query('SELECT DATABASE()')->fetchColumn())) {
            ApiResponse::error('API_KEYS_UNAVAILABLE','API key management is not available yet.',503);
        }

        $user = AuthSession::current($pdo);

        if ($user === null) {

            session_write_close();

            ApiResponse::error(
                'UNAUTHENTICATED',
                'Authentication required.',
                401
            );
        }


        //--------------------------------------------------
        // Protect mutation requests against CSRF
        //--------------------------------------------------

        if ($method === 'POST') {

            CsrfProtection::requireValid();
        }


        //--------------------------------------------------
        // Release session lock before database operations
        //--------------------------------------------------

        session_write_close();


        //--------------------------------------------------
        // Read request parameters
        //--------------------------------------------------

        $input = $method === 'POST'
            ? ApiRequest::json()
            : $_GET;


        //--------------------------------------------------
        // Return authenticated request context
        //--------------------------------------------------

        return [
            'pdo' => $pdo,
            'user_id' => (int) $user['id'],
            'session_version' => (string) $user['session_version'],
            'input' => $input
        ];
    }


    /************************************************************************
     *
     * Validate allowed request fields
     *
     ************************************************************************/

    public static function requireAllowedFields(
        array $input,
        array $allowedFields
    ): void {

        foreach (array_keys($input) as $field) {

            if (!in_array($field, $allowedFields, true)) {

                throw new InvalidArgumentException(
                    'Unexpected request parameter.'
                );
            }
        }
    }


    /************************************************************************
     *
     * Resolve account ID
     *
     ************************************************************************/

    public static function accountId(
        array $input
    ): int {

        $value = $input['account_id'] ?? null;

        //--------------------------------------------------
        // Require integer account IDs in JSON requests
        //--------------------------------------------------

        if (
            ApiRequest::method() === 'POST' &&
            !is_int($value)
        ) {

            throw new InvalidArgumentException(
                'Invalid account ID.'
            );
        }

        if (
            !is_int($value) &&
            !is_string($value)
        ) {

            throw new InvalidArgumentException(
                'Invalid account ID.'
            );
        }

        if (
            is_string($value) &&
            !preg_match('/\A[1-9][0-9]*\z/', $value)
        ) {

            throw new InvalidArgumentException(
                'Invalid account ID.'
            );
        }

        $accountId = filter_var(
            $value,
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1
                ]
            ]
        );

        if ($accountId === false) {

            throw new InvalidArgumentException(
                'Invalid account ID.'
            );
        }

        return $accountId;
    }


    /************************************************************************
     *
     * Resolve required string parameter
     *
     ************************************************************************/

    public static function requiredString(
        array $input,
        string $field
    ): string {

        if (!is_string($input[$field] ?? null)) {

            throw new InvalidArgumentException(
                'Invalid or missing request parameter: ' . $field
            );
        }

        return $input[$field];
    }


    /************************************************************************
     *
     * Resolve nullable string parameter
     *
     ************************************************************************/

    public static function nullableString(
        array $input,
        string $field,
        bool $required = false
    ): ?string {

        if (!array_key_exists($field, $input)) {

            if ($required) {

                throw new InvalidArgumentException(
                    'Missing request parameter: ' . $field
                );
            }

            return null;
        }

        $value = $input[$field];

        if ($value !== null && !is_string($value)) {

            throw new InvalidArgumentException(
                'Invalid request parameter: ' . $field
            );
        }

        return $value;
    }
}