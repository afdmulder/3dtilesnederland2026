<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland CSRF Token Endpoint
 *
 ************************************************************************/

require_once __DIR__ . '/../../lib/ApiResponse.php';
require_once __DIR__ . '/../../lib/TestAccountRuntime.php';
require_once __DIR__ . '/../../lib/ApiRequest.php';


try {

    require_once __DIR__ . '/../../lib/CsrfProtection.php';
    if (!TestAccountRuntime::allowed()) ApiResponse::error('ACCOUNT_UNAVAILABLE','Account unavailable.',503);


    //--------------------------------------------------
    // Validate request method
    //--------------------------------------------------

    ApiRequest::requireMethod('GET');


    //--------------------------------------------------
    // Get or generate CSRF token
    //--------------------------------------------------

    $token = CsrfProtection::token();


    //--------------------------------------------------
    // Release session lock
    //--------------------------------------------------

    session_write_close();


    //--------------------------------------------------
    // Send response
    //--------------------------------------------------

    ApiResponse::success([

        'csrf_token' => $token

    ]);

} catch (Throwable $exception) {

    error_log(
        'CSRF endpoint processing failed.'
    );

    ApiResponse::error(

        'INTERNAL_ERROR',

        'An internal error occurred.',

        500

    );
}