<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland API Key Detail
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
        ['account_id', 'uuid']
    );

    $accountId = ApiKeyRequest::accountId($input);

    $uuid = ApiKeyRequest::requiredString(
        $input,
        'uuid'
    );


    //--------------------------------------------------
    // Retrieve API key metadata
    //--------------------------------------------------

    $key = ApiKeyService::getByUuid(
        $context['pdo'],
        $context['user_id'],
        $accountId,
        $context['session_version'],
        $uuid
    );


    //--------------------------------------------------
    // Return response
    //--------------------------------------------------

    ApiResponse::success([
        'key' => $key
    ]);

} catch (InvalidArgumentException $e) {

    ApiResponse::error(
        'INVALID_REQUEST',
        'Invalid request parameters.',
        400
    );

} catch (DomainException $e) {

    if ($e->getMessage() === 'API key not found.') {

        ApiResponse::error(
            'API_KEY_NOT_FOUND',
            'API key not found.',
            404
        );
    }

    ApiResponse::error(
        'ACCESS_DENIED',
        'Account access denied.',
        403
    );

} catch (Throwable $e) {

    error_log('API key detail processing failed.');

    ApiResponse::error(
        'INTERNAL_ERROR',
        'An internal error occurred.',
        500
    );
}