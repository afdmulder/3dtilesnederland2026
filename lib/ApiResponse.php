<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland API Response
 *
 ************************************************************************/

final class ApiResponse
{

    /************************************************************************
     *
     * Send JSON response
     *
     ************************************************************************/

    public static function json(
        array $data,
        int $status = 200
    ): never {

        //--------------------------------------------------
        // Encode response
        //--------------------------------------------------

        try {

            $json = json_encode(
                $data,
                JSON_UNESCAPED_SLASHES |
                JSON_UNESCAPED_UNICODE |
                JSON_THROW_ON_ERROR
            );

        } catch (JsonException $exception) {

            error_log(
                'API response JSON encoding failed.'
            );

            $status = 500;

            $json = '{"ok":false,"error":{'
                . '"code":"INTERNAL_ERROR",'
                . '"message":"An internal error occurred."'
                . '}}';
        }


        //--------------------------------------------------
        // HTTP status
        //--------------------------------------------------

        http_response_code($status);


        //--------------------------------------------------
        // Response headers
        //--------------------------------------------------

        header(
            'Content-Type: application/json; charset=utf-8'
        );

        header(
            'Cache-Control: no-store'
        );

        header(
            'X-Content-Type-Options: nosniff'
        );


        //--------------------------------------------------
        // Send response
        //--------------------------------------------------

        echo $json;

        exit;
    }


    /************************************************************************
     *
     * Send successful response
     *
     ************************************************************************/

    public static function success(
        array $data = [],
        int $status = 200
    ): never {

        self::json(
            [
                'ok' => true,
                'data' => $data
            ],
            $status
        );
    }


    /************************************************************************
     *
     * Send error response
     *
     ************************************************************************/

    public static function error(
        string $code,
        string $message,
        int $status
    ): never {

        self::json(
            [
                'ok' => false,

                'error' => [
                    'code' => $code,
                    'message' => $message
                ]
            ],
            $status
        );
    }
}