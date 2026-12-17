<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland API Key Status Request
 *
 ************************************************************************/

require_once __DIR__ . '/ApiResponse.php';


final class ApiKeyStatusRequest
{

    /************************************************************************
     *
     * Process API key status mutation
     *
     ************************************************************************/

    public static function handle(
        string $action
    ): never {

        try {

            require_once __DIR__ . '/ApiKeyRequest.php';
            require_once __DIR__ . '/ApiKeyService.php';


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
                ['account_id', 'uuid']
            );

            $accountId = ApiKeyRequest::accountId($input);

            $uuid = ApiKeyRequest::requiredString(
                $input,
                'uuid'
            );


            //--------------------------------------------------
            // Execute status mutation within transaction
            //--------------------------------------------------

            $pdo->beginTransaction();

            try {

                $key = match ($action) {

                    'deactivate' => ApiKeyService::deactivate(
                        $pdo,
                        $context['user_id'],
                        $accountId,
                        $context['session_version'],
                        $uuid
                    ),

                    'reactivate' => ApiKeyService::reactivate(
                        $pdo,
                        $context['user_id'],
                        $accountId,
                        $context['session_version'],
                        $uuid
                    ),

                    'revoke' => ApiKeyService::revoke(
                        $pdo,
                        $context['user_id'],
                        $accountId,
                        $context['session_version'],
                        $uuid
                    ),

                    default => throw new LogicException(
                        'Unsupported API key action.'
                    )
                };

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

            switch ($e->getMessage()) {

                case 'API key not found.':

                    ApiResponse::error(
                        'API_KEY_NOT_FOUND',
                        'API key not found.',
                        404
                    );

                case 'Revoked API keys cannot be reactivated or deactivated.':

                    ApiResponse::error(
                        'API_KEY_REVOKED',
                        'API key has been revoked.',
                        409
                    );

                case 'Expired API keys cannot be reactivated.':

                    ApiResponse::error(
                        'API_KEY_EXPIRED',
                        'Expired API keys cannot be reactivated.',
                        409
                    );

                case 'API key status changed. Retry the request.':

                    ApiResponse::error(
                        'API_KEY_STATUS_CONFLICT',
                        'API key status changed. Retry the request.',
                        409
                    );

                case 'API access denied.':

                    ApiResponse::error(
                        'API_ACCESS_DENIED',
                        'API access denied.',
                        403
                    );

                default:

                    ApiResponse::error(
                        'ACCESS_DENIED',
                        'Account access denied.',
                        403
                    );
            }

        } catch (Throwable $e) {

            error_log('API key status processing failed.');

            ApiResponse::error(
                'INTERNAL_ERROR',
                'An internal error occurred.',
                500
            );
        }
    }
}