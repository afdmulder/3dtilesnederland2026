<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland API Request
 *
 ************************************************************************/

require_once __DIR__ . '/ApiResponse.php';


final class ApiRequest
{

    /************************************************************************
     *
     * Get HTTP request method
     *
     ************************************************************************/

    public static function method(): string {

        return strtoupper(
            $_SERVER['REQUEST_METHOD'] ?? ''
        );
    }


    /************************************************************************
     *
     * Require allowed HTTP methods
     *
     ************************************************************************/

    public static function requireMethod(
        string ...$allowedMethods
    ): void {

        $allowedMethods = array_map(
            'strtoupper',
            $allowedMethods
        );

        if (
            !in_array(
                self::method(),
                $allowedMethods,
                true
            )
        ) {

            header(
                'Allow: ' . implode(', ', $allowedMethods)
            );

            ApiResponse::error(
                'METHOD_NOT_ALLOWED',
                'HTTP method not allowed.',
                405
            );
        }
    }


    /************************************************************************
     *
     * Read and validate JSON request body
     *
     ************************************************************************/

    public static function json(
        int $maxBytes = 65536
    ): array {

        //--------------------------------------------------
        // Validate content type
        //--------------------------------------------------

        $contentType = strtolower(
            trim(
                explode(
                    ';',
                    $_SERVER['CONTENT_TYPE'] ?? ''
                )[0]
            )
        );

        if ($contentType !== 'application/json') {

            ApiResponse::error(
                'UNSUPPORTED_MEDIA_TYPE',
                'Content-Type must be application/json.',
                415
            );
        }


        //--------------------------------------------------
        // Validate declared request size
        //--------------------------------------------------

        $contentLength =
            $_SERVER['CONTENT_LENGTH'] ?? null;

        if (
            $contentLength !== null &&
            (int) $contentLength > $maxBytes
        ) {

            ApiResponse::error(
                'PAYLOAD_TOO_LARGE',
                'Request body is too large.',
                413
            );
        }


        //--------------------------------------------------
        // Read request body with size limit
        //--------------------------------------------------

        $rawBody = file_get_contents(
            'php://input',
            false,
            null,
            0,
            $maxBytes + 1
        );

        if ($rawBody === false) {

            ApiResponse::error(
                'INVALID_REQUEST',
                'Unable to read request body.',
                400
            );
        }

        if (strlen($rawBody) > $maxBytes) {

            ApiResponse::error(
                'PAYLOAD_TOO_LARGE',
                'Request body is too large.',
                413
            );
        }

        if (trim($rawBody) === '') {

            ApiResponse::error(
                'EMPTY_REQUEST_BODY',
                'Request body is empty.',
                400
            );
        }


        //--------------------------------------------------
        // Decode JSON
        //--------------------------------------------------

        try {

            $data = json_decode(
                $rawBody,
                false,
                64,
                JSON_THROW_ON_ERROR
            );

        } catch (JsonException $exception) {

            ApiResponse::error(
                'INVALID_JSON',
                'Invalid JSON request body.',
                400
            );
        }


        //--------------------------------------------------
        // Require JSON object
        //--------------------------------------------------

        if (!$data instanceof stdClass) {

            ApiResponse::error(
                'INVALID_JSON_OBJECT',
                'Request body must be a JSON object.',
                400
            );
        }

        return (array) $data;
    }


    /************************************************************************
     *
     * Get client IP address
     *
     ************************************************************************/

    public static function clientIp(): ?string {

        $ip = $_SERVER['REMOTE_ADDR'] ?? '';

        if (
            filter_var(
                $ip,
                FILTER_VALIDATE_IP
            ) === false
        ) {

            return null;
        }

        return $ip;
    }


    /************************************************************************
     *
     * Get client user agent
     *
     ************************************************************************/

    public static function userAgent(): ?string {

        $userAgent = trim(
            $_SERVER['HTTP_USER_AGENT'] ?? ''
        );

        if ($userAgent === '') {

            return null;
        }

        return mb_substr(
            mb_scrub($userAgent, 'UTF-8'),
            0,
            500,
            'UTF-8'
        );
    }
}