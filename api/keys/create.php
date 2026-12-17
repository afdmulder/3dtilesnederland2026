<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland API Key Creation
 *
 ************************************************************************/

require_once __DIR__ . '/../../lib/ApiResponse.php';

try {

    require_once __DIR__ . '/../../lib/ApiKeyRequest.php';
    require_once __DIR__ . '/../../lib/ApiKeyService.php';


    //--------------------------------------------------
    // Initialize authenticated request
    //--------------------------------------------------

    $context = ApiKeyRequest::initialize('POST');

    $pdo = $context['pdo'];
    $input = $context['input'];


    //--------------------------------------------------
    // Validate request parameters
    //--------------------------------------------------

    ApiKeyRequest::requireAllowedFields(
        $input,
        [
            'account_id',
            'name',
            'description',
            'expires_at'
        ]
    );

    $accountId = ApiKeyRequest::accountId($input);

    $name = ApiKeyRequest::requiredString(
        $input,
        'name'
    );

    $description = ApiKeyRequest::nullableString(
        $input,
        'description'
    );

    $expiresAt = ApiKeyRequest::nullableString(
        $input,
        'expires_at'
    );


    //--------------------------------------------------
    // Create API key within database transaction
    //--------------------------------------------------

    $pdo->beginTransaction();

    try {

        $key = ApiKeyService::create(
            $pdo,
            $context['user_id'],
            $accountId,
            $context['session_version'],
            $name,
            $description,
            $expiresAt
        );

        $pdo->commit();

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {

            $pdo->rollBack();
        }

        throw $e;
    }


    //--------------------------------------------------
    // Return original API key only after successful commit
    //--------------------------------------------------

    ApiResponse::success(
        [
            'key' => $key
        ],
        201
    );

} catch (InvalidArgumentException $e) {

    ApiResponse::error(
        'INVALID_REQUEST',
        'Invalid request parameters.',
        400
    );

} catch (DomainException $e) {

    if ($e->getMessage() === 'API key quota exceeded.') {

        ApiResponse::error(
            'API_KEY_QUOTA_EXCEEDED',
            'API key quota exceeded.',
            409
        );
    }

    if ($e->getMessage() === 'API access denied.') {

        ApiResponse::error(
            'API_ACCESS_DENIED',
            'API access denied.',
            403
        );
    }

    ApiResponse::error(
        'ACCESS_DENIED',
        'Account access denied.',
        403
    );

} catch (Throwable $e) {

    error_log('API key creation processing failed.');

    ApiResponse::error(
        'INTERNAL_ERROR',
        'An internal error occurred.',
        500
    );
}