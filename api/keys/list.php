<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland API Key List
 *
 ************************************************************************/

require_once __DIR__ . '/../../lib/ApiResponse.php';

try {

    require_once __DIR__ . '/../../lib/ApiKeyRequest.php';
    require_once __DIR__ . '/../../lib/ApiKeyService.php';


    //--------------------------------------------------
    // Initialize authenticated request
    //--------------------------------------------------

    $context = ApiKeyRequest::initialize('GET');

    $input = $context['input'];


    //--------------------------------------------------
    // Validate request parameters
    //--------------------------------------------------

    ApiKeyRequest::requireAllowedFields(
        $input,
        ['account_id']
    );

    $accountId = ApiKeyRequest::accountId($input);


    //--------------------------------------------------
    // Retrieve API key metadata
    //--------------------------------------------------

    $keys = ApiKeyService::getAll(
        $context['pdo'],
        $context['user_id'],
        $accountId,
        $context['session_version']
    );


    //--------------------------------------------------
    // Return response
    //--------------------------------------------------

    ApiResponse::success([
        'keys' => $keys
    ]);

} catch (InvalidArgumentException $e) {

    ApiResponse::error(
        'INVALID_REQUEST',
        'Invalid request parameters.',
        400
    );

} catch (DomainException $e) {

    ApiResponse::error(
        'ACCESS_DENIED',
        'Account access denied.',
        403
    );

} catch (Throwable $e) {

    error_log('API key list processing failed.');

    ApiResponse::error(
        'INTERNAL_ERROR',
        'An internal error occurred.',
        500
    );
}