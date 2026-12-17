<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland API Key Update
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
            'uuid',
            'name',
            'description',
            'expires_at'
        ]
    );

    $accountId = ApiKeyRequest::accountId($input);

    $uuid = ApiKeyRequest::requiredString(
        $input,
        'uuid'
    );

    $name = ApiKeyRequest::requiredString(
        $input,
        'name'
    );

    $description = ApiKeyRequest::nullableString(
        $input,
        'description',
        true
    );

    $expiresAt = ApiKeyRequest::nullableString(
        $input,
        'expires_at',
        true
    );


    //--------------------------------------------------
    // Update API key within database transaction
    //--------------------------------------------------

    $pdo->beginTransaction();

    try {

        $key = ApiKeyService::update(
            $pdo,
            $context['user_id'],
            $accountId,
            $context['session_version'],
            $uuid,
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
    // Return updated API key metadata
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

    if (
        $e->getMessage() ===
        'Revoked API keys cannot be modified.'
    ) {

        ApiResponse::error(
            'API_KEY_REVOKED',
            'Revoked API keys cannot be modified.',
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

    error_log('API key update processing failed.');

    ApiResponse::error(
        'INTERNAL_ERROR',
        'An internal error occurred.',
        500
    );
}