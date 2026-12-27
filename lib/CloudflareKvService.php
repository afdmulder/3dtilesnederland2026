<?php

declare(strict_types=1);

require_once __DIR__ . '/ApiKeyRuntime.php';


/************************************************************************
 *
 * 3DTilesNederland Cloudflare KV Service
 *
 ************************************************************************/

//--------------------------------------------------
// Cloudflare KV exceptions
//--------------------------------------------------

final class CloudflareKvHttpException extends RuntimeException
{
}

final class CloudflareKvTransportException extends RuntimeException
{
}

final class CloudflareKvService
{
    private const API_BASE_URL =
        'https://api.cloudflare.com/client/v4';

    private const CONNECT_TIMEOUT = 10;

    private const REQUEST_TIMEOUT = 30;

    private string $baseUrl;

    private string $apiToken;

    private string $environment;


    /************************************************************************
     *
     * Initialize Cloudflare KV configuration
     *
     ************************************************************************/

    public function __construct()
    {
        //--------------------------------------------------
        // Restrict service to LOCAL or the explicitly enabled TEST CLI worker
        //--------------------------------------------------

        $environment = getenv('APP_ENV');
        if ($environment !== 'local' && !ApiKeyRuntime::testSyncAllowedFromEnv()) {
            throw new RuntimeException(
                'Cloudflare KV service requires an authorized environment.'
            );
        }

        //--------------------------------------------------
        // Read configuration
        //--------------------------------------------------

        $accountId = getenv('CLOUDFLARE_ACCOUNT_ID');

        $namespaceId = getenv('CLOUDFLARE_KV_NAMESPACE_ID');

        $apiToken = getenv('CLOUDFLARE_API_TOKEN');

        //--------------------------------------------------
        // Validate account and namespace
        //--------------------------------------------------

        if ($accountId !== ApiKeyRuntime::ACCOUNT_ID) {

            throw new RuntimeException(
                'Cloudflare account identity mismatch.'
            );
        }

        if ($namespaceId !== ApiKeyRuntime::namespaceId($environment)) {

            throw new RuntimeException(
                'Cloudflare namespace identity mismatch.'
            );
        }

        //--------------------------------------------------
        // Validate API token
        //--------------------------------------------------

        if (
            !is_string($apiToken) ||
            $apiToken === '' ||
            preg_match('/[^\x21-\x7E]/', $apiToken)
        ) {

            throw new RuntimeException(
                'Invalid or missing Cloudflare API token.'
            );
        }

        //--------------------------------------------------
        // Validate cURL availability
        //--------------------------------------------------

        if (!extension_loaded('curl')) {

            throw new RuntimeException(
                'PHP cURL extension is unavailable.'
            );
        }

        //--------------------------------------------------
        // Initialize service configuration
        //--------------------------------------------------

        $this->apiToken = $apiToken;
        $this->environment = $environment;

        $this->baseUrl =
            self::API_BASE_URL .
            '/accounts/' . $accountId .
            '/storage/kv/namespaces/' . $namespaceId .
            '/values/';
    }


    /************************************************************************
     *
     * Retrieve KV record
     *
     ************************************************************************/

    public function get(string $key): ?array
    {
        $this->validateKey($key);

        $response = $this->request(
            'GET',
            $key
        );

        //--------------------------------------------------
        // Check for a missing KV record
        //--------------------------------------------------

        if ($response['status'] === 404) {

            $error = json_decode(
                $response['body'],
                true,
                64
            );

            if (
                is_array($error) &&
                ($error['success'] ?? null) === false &&
                is_array($error['errors'] ?? null) &&
                count($error['errors']) === 1 &&
                ($error['errors'][0]['code'] ?? null) === 10009
            ) {

                return null;
            }
        }

        //--------------------------------------------------
        // Validate HTTP status
        //--------------------------------------------------

        $this->requireSuccessfulStatus(
            $response['status']
        );

        //--------------------------------------------------
        // Decode stored JSON object
        //--------------------------------------------------

        try {

            $value = json_decode(
                $response['body'],
                false,
                64,
                JSON_THROW_ON_ERROR
            );

        } catch (JsonException) {

            throw new RuntimeException(
                'Invalid Cloudflare KV record JSON.'
            );
        }

        if (!$value instanceof stdClass) {

            throw new RuntimeException(
                'Cloudflare KV record must be a JSON object.'
            );
        }

        return json_decode(
            $response['body'],
            true,
            64,
            JSON_THROW_ON_ERROR
        );
    }


    /************************************************************************
     *
     * Create or update KV record
     *
     ************************************************************************/

    public function put(
        string $key,
        array $value
    ): void {

        $this->validateKey($key);

        //--------------------------------------------------
        // Require a JSON object
        //--------------------------------------------------

        if (array_is_list($value)) {

            throw new InvalidArgumentException(
                'Cloudflare KV value must be an associative array.'
            );
        }

        //--------------------------------------------------
        // Encode JSON value
        //--------------------------------------------------

        try {

            $body = json_encode(
                $value,
                JSON_UNESCAPED_SLASHES |
                JSON_UNESCAPED_UNICODE |
                JSON_THROW_ON_ERROR,
                64
            );

        } catch (JsonException) {

            throw new InvalidArgumentException(
                'Unable to encode Cloudflare KV value.'
            );
        }

        //--------------------------------------------------
        // Write KV record
        //--------------------------------------------------

        $response = $this->request(
            'PUT',
            $key,
            $body
        );

        $this->requireSuccessfulMutation($response);
    }


    /************************************************************************
     *
     * Delete KV record
     *
     ************************************************************************/

    public function delete(string $key): void
    {
        $this->validateKey($key);

        $response = $this->request(
            'DELETE',
            $key
        );

        $this->requireSuccessfulMutation($response);
    }


    /************************************************************************
     *
     * Validate SHA-256 KV key
     *
     ************************************************************************/

    private function validateKey(string $key): void
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $key)) {

            throw new InvalidArgumentException(
                'Invalid Cloudflare KV key.'
            );
        }
    }


    /************************************************************************
     *
     * Execute Cloudflare REST API request
     *
     ************************************************************************/

    private function request(
        string $method,
        string $key,
        ?string $body = null
    ): array {

        //--------------------------------------------------
        // Keep the instantiated service bound to its original runtime.
        //--------------------------------------------------

        if (getenv('APP_ENV') !== $this->environment ||
            ($this->environment === 'test' && !ApiKeyRuntime::testSyncAllowedFromEnv()) ||
            getenv('CLOUDFLARE_ACCOUNT_ID') !== ApiKeyRuntime::ACCOUNT_ID ||
            getenv('CLOUDFLARE_KV_NAMESPACE_ID') !== ApiKeyRuntime::namespaceId($this->environment)) {
            throw new RuntimeException('Cloudflare runtime scope changed.');
        }

        $ch = curl_init(
            $this->baseUrl . rawurlencode($key)
        );

        if ($ch === false) {

            throw new RuntimeException(
                'Unable to initialize Cloudflare request.'
            );
        }

        try {

            //--------------------------------------------------
            // Prepare HTTP headers
            //--------------------------------------------------

            $headers = [

                'Authorization: Bearer ' . $this->apiToken,

                'Accept: application/json'

            ];

            if ($body !== null) {

                $headers[] =
                    'Content-Type: application/json';
            }

            //--------------------------------------------------
            // Configure secure HTTP transport
            //--------------------------------------------------

            $options = [

                CURLOPT_RETURNTRANSFER => true,

                CURLOPT_CUSTOMREQUEST => $method,

                CURLOPT_CONNECTTIMEOUT =>
                    self::CONNECT_TIMEOUT,

                CURLOPT_TIMEOUT =>
                    self::REQUEST_TIMEOUT,

                CURLOPT_SSL_VERIFYPEER => true,

                CURLOPT_SSL_VERIFYHOST => 2,

                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,

                CURLOPT_FOLLOWLOCATION => false,

                CURLOPT_VERBOSE => false,

                CURLOPT_HTTPHEADER => $headers

            ];

            if ($body !== null) {

                $options[CURLOPT_POSTFIELDS] = $body;
            }

            if (!curl_setopt_array($ch, $options)) {

                throw new RuntimeException(
                    'Unable to configure Cloudflare request.'
                );
            }

            //--------------------------------------------------
            // Execute request
            //--------------------------------------------------

            $response = curl_exec($ch);

            $errorCode = curl_errno($ch);

            $status = (int) curl_getinfo(
                $ch,
                CURLINFO_HTTP_CODE
            );

            //--------------------------------------------------
            // Validate transport result
            //--------------------------------------------------

            if (
                !is_string($response) ||
                $errorCode !== 0
            ) {
                throw new CloudflareKvTransportException(
                    'Cloudflare transport error: ' . $errorCode,
                    $errorCode
                );
            }

            return [

                'status' => $status,

                'body' => $response

            ];

        } finally {

            curl_close($ch);
        }
    }


    /************************************************************************
     *
     * Validate HTTP response status
     *
     ************************************************************************/

    private function requireSuccessfulStatus(
        int $status
    ): void {

        if ($status < 200 || $status >= 300) {

            throw new CloudflareKvHttpException(
                'Cloudflare HTTP error: ' . $status,
                $status
            );
        }
    }


    /************************************************************************
     *
     * Validate Cloudflare mutation response
     *
     ************************************************************************/

    private function requireSuccessfulMutation(
        array $response
    ): void {

        //--------------------------------------------------
        // Validate HTTP status
        //--------------------------------------------------

        $this->requireSuccessfulStatus(
            $response['status']
        );

        //--------------------------------------------------
        // Decode Cloudflare API response
        //--------------------------------------------------

        try {

            $data = json_decode(
                $response['body'],
                true,
                64,
                JSON_THROW_ON_ERROR
            );

        } catch (JsonException) {

            throw new RuntimeException(
                'Invalid Cloudflare API response.'
            );
        }

        //--------------------------------------------------
        // Validate Cloudflare success indicator
        //--------------------------------------------------

        if (
            !is_array($data) ||
            ($data['success'] ?? false) !== true
        ) {

            throw new RuntimeException(
                'Cloudflare KV mutation failed.'
            );
        }
    }
}