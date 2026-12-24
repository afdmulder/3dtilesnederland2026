<?php

declare(strict_types=1);

/************************************************************************
 *
 * 3DTilesNederland API Key Access Request
 *
 ************************************************************************/

require_once __DIR__ . '/ApiResponse.php';

final class ApiKeyAccessRequest
{
    public static function handle(string $kind, string $action): never
    {
        try {
            require_once __DIR__ . '/ApiKeyRequest.php';
            require_once __DIR__ . '/ApiKeyAccessService.php';
            require_once __DIR__ . '/OriginValidator.php';

            //--------------------------------------------------
            // Resolve endpoint configuration and authenticate
            //--------------------------------------------------

            if (!in_array($kind, ['origins', 'datasets'], true) ||
                !in_array($action, ['list', 'add', 'remove'], true)) {
                throw new LogicException('Unsupported access action.');
            }

            $read = $action === 'list';
            $field = $kind === 'origins' ? 'origin' : 'dataset_code';
            $context = ApiKeyRequest::initialize($read ? 'GET' : 'POST');
            $pdo = $context['pdo'];
            $input = $context['input'];

            //--------------------------------------------------
            // Validate request parameters
            //--------------------------------------------------

            ApiKeyRequest::requireAllowedFields(
                $input,
                $read ? ['account_id', 'uuid'] : ['account_id', 'uuid', $field]
            );
            $accountId = ApiKeyRequest::accountId($input);
            $uuid = ApiKeyRequest::requiredString($input, 'uuid');
            $args = [$pdo, $context['user_id'], $accountId,
                $context['session_version'], $uuid];

            //--------------------------------------------------
            // Read assigned access or execute atomic mutation
            //--------------------------------------------------

            if ($read) {
                $result = $kind === 'origins'
                    ? ApiKeyAccessService::getOrigins(...$args)
                    : ApiKeyAccessService::getDatasets(...$args);
            } else {
                $args[] = ApiKeyRequest::requiredString($input, $field);
                $pdo->beginTransaction();
                try {
                    $result = match ($kind . ':' . $action) {
                        'origins:add' => ApiKeyAccessService::addOrigin(...$args),
                        'origins:remove' => ApiKeyAccessService::removeOrigin(...$args),
                        'datasets:add' => ApiKeyAccessService::addDataset(...$args),
                        'datasets:remove' => ApiKeyAccessService::removeDataset(...$args),
                        default => throw new LogicException('Unsupported access action.')
                    };
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
            }

            //--------------------------------------------------
            // Return assigned rights, not effective KV access
            //--------------------------------------------------

            $data = [$kind => $result];
            if ($read && $kind === 'origins') {
                $data['presets'] = OriginValidator::getPresets();
            }
            if ($read && $kind === 'datasets') {
                // getDatasets above has already authorized account membership
                // and resolved the key. Expose only published entitled codes,
                // never storage prefixes or internal IDs.
                require_once __DIR__ . '/SubscriptionService.php';
                $data['available'] = [];
                try {
                    $subscription = SubscriptionService::requireApiAccess($pdo, $accountId);
                    foreach (SubscriptionService::getAvailableDatasets($pdo, $subscription['plan_id']) as $dataset) {
                        $data['available'][] = [
                            'code' => $dataset['code'],
                            'entrypoint' => $dataset['entrypoint']
                        ];
                    }
                } catch (DomainException $e) {
                    if ($e->getMessage() !== 'API access denied.') {
                        throw $e;
                    }
                }
            }
            ApiResponse::success($data);

        } catch (InvalidArgumentException $e) {
            ApiResponse::error('INVALID_REQUEST', 'Invalid request parameters.', 400);
        } catch (DomainException $e) {
            [$code, $message, $status] = match ($e->getMessage()) {
                'API key not found.' => ['API_KEY_NOT_FOUND', 'API key not found.', 404],
                'Revoked API keys cannot be modified.' => ['API_KEY_REVOKED', 'API key has been revoked.', 409],
                'Expired API keys cannot receive additional access rights.' => ['API_KEY_EXPIRED', 'API key has expired.', 409],
                'API key origin quota exceeded.' => ['ORIGIN_QUOTA_EXCEEDED', 'API key origin quota exceeded.', 409],
                'API access denied.' => ['API_ACCESS_DENIED', 'API access denied.', 403],
                'Dataset access denied.' => ['DATASET_ACCESS_DENIED', 'Dataset access denied.', 403],
                default => ['ACCESS_DENIED', 'Account access denied.', 403]
            };
            ApiResponse::error($code, $message, $status);
        } catch (Throwable $e) {
            error_log('API key access processing failed.');
            ApiResponse::error('INTERNAL_ERROR', 'An internal error occurred.', 500);
        }
    }
}
