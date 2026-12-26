<?php
declare(strict_types=1);

require_once __DIR__.'/TestAccountRuntime.php';

/**
 * Server-side client for the independent UrbanPixels billing service.
 * External user IDs are account UUIDs, never email addresses or user UUIDs.
 */
final class BillingClient
{
    private string $clientId;
    private const PRODUCT = 'standard';
    private string $baseUrl;
    private string $secret;
    private Closure $transport;

    public function __construct(?callable $transport = null)
    {
        if (getenv('BILLING_ENABLED') !== 'true') {
            throw new RuntimeException('Billing disabled', 503);
        }
        $env = getenv('APP_ENV');
        $url = rtrim(getenv('BILLING_API_URL') ?: '', '/');
        $parts = parse_url($url);
        $secret = getenv('BILLING_CLIENT_SECRET') ?: '';

        if (!in_array($env, ['local', 'test', 'prod'], true)
            || !filter_var($url, FILTER_VALIDATE_URL)
            || !is_array($parts)
            || ($parts['path'] ?? '') !== '/api/v1'
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || !(($parts['scheme'] ?? '') === 'https'
                || ($env === 'local' && ($parts['scheme'] ?? '') === 'http'
                    && in_array($parts['host'] ?? '', ['localhost','127.0.0.1','[::1]'], true)))
            || ($env === 'test' && $url !== 'https://billing-test.urbanpixels.nl/api/v1')
            || getenv('BILLING_CLIENT_ID') !== TestAccountRuntime::billingClientId($env)
            || $secret === '' || !preg_match('/^[\x21-\x7e]+$/D', $secret)) {
            throw new RuntimeException('Invalid billing configuration', 503);
        }

        $this->clientId = TestAccountRuntime::billingClientId($env);
        $this->baseUrl = $url;
        $this->secret = $secret;
        $this->transport = $transport === null
            ? Closure::fromCallable([$this, 'http'])
            : Closure::fromCallable($transport);
    }

    /** Verify credentials, application identity and the paid product. */
    public function verifyConfiguration(): void
    {
        if (($this->request('/health', null, false)['ok'] ?? null) !== true
            || ($this->request('/ready')['ok'] ?? null) !== true
            || ($this->request('/application')['id'] ?? null) !== $this->clientId) {
            throw new RuntimeException('Billing application verification failed', 502);
        }
        $products = $this->request('/products')['products'] ?? null;
        if (!is_array($products) || !array_is_list($products)) {
            throw new RuntimeException('Invalid billing products response', 502);
        }
        foreach ($products as $product) {
            if (is_array($product) && ($product['code'] ?? null) === self::PRODUCT) return;
        }
        throw new RuntimeException('Billing STANDARD product unavailable', 503);
    }

    public function createCheckout(string $accountUuid, string $requestId): array
    {
        self::validateAccount($accountUuid);
        if (!preg_match('/^[A-Za-z0-9_-]{16,100}$/D', $requestId)) {
            throw new InvalidArgumentException('Invalid checkout request ID');
        }
        $data = $this->request('/checkout', [
            'external_user_id'=>$accountUuid,
            'product'=>self::PRODUCT,
            'request_id'=>$requestId
        ]);
        $session = $data['session_id'] ?? null;
        if (!is_string($session) || !preg_match('/^cs_[A-Za-z0-9_]+$/D', $session)) {
            throw new RuntimeException('Invalid billing checkout session', 502);
        }
        return ['url'=>self::stripeUrl($data['url'] ?? null, 'checkout.stripe.com'), 'session_id'=>$session];
    }

    public function createPortal(string $accountUuid): array
    {
        self::validateAccount($accountUuid);
        $data = $this->request('/portal', ['external_user_id'=>$accountUuid]);
        return ['url'=>self::stripeUrl($data['url'] ?? null, 'billing.stripe.com')];
    }

    /** Read the central snapshot. This does not grant DATA access. */
    public function getSubscriptions(string $accountUuid): array
    {
        self::validateAccount($accountUuid);
        $data = $this->request('/subscriptions?external_user_id='.rawurlencode($accountUuid));
        $customer = $data['stripe_customer_id'] ?? null;
        $subscriptions = $data['subscriptions'] ?? null;
        if (!is_string($customer) || !preg_match('/^cus_[A-Za-z0-9_]+$/D', $customer)
            || !is_array($subscriptions) || !array_is_list($subscriptions)) {
            throw new RuntimeException('Invalid billing subscriptions response', 502);
        }
        foreach ($subscriptions as $snapshot) {
            if (!is_array($snapshot) || ($snapshot['external_user_id'] ?? null) !== $accountUuid) {
                throw new RuntimeException('Billing account mismatch', 502);
            }
        }
        return ['stripe_customer_id'=>$customer, 'subscriptions'=>$subscriptions];
    }

    private static function validateAccount(string $uuid): void
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $uuid)) {
            throw new InvalidArgumentException('Invalid account UUID');
        }
    }

    private static function stripeUrl(mixed $url, string $host): string
    {
        $parts = is_string($url) ? parse_url($url) : false;
        if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)
            || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? '') !== $host
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['port'])) {
            throw new RuntimeException('Invalid hosted billing URL', 502);
        }
        return $url;
    }

    private function request(string $path, ?array $payload = null, bool $authenticated = true): array
    {
        $headers = ['Accept: application/json'];
        if ($authenticated) {
            $headers[] = 'X-Client-Id: '.$this->clientId;
            $headers[] = 'X-Client-Secret: '.$this->secret;
        }
        if ($payload !== null) $headers[] = 'Content-Type: application/json';

        [$status, $body] = ($this->transport)(
            $this->baseUrl.$path,
            $headers,
            $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR)
        );
        if ($status < 200 || $status >= 300) {
            // Do not leak remote error bodies or secrets.
            $code = in_array($status, [400,401,404,409,429], true) ? $status : 502;
            throw new RuntimeException('Billing request failed', $code);
        }
        try {
            $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid billing JSON response', 502);
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new RuntimeException('Invalid billing response', 502);
        }
        return $data;
    }

    private function http(string $url, array $headers, ?string $body): array
    {
        if (!extension_loaded('curl')) throw new RuntimeException('Billing cURL unavailable', 503);
        $curl = curl_init($url);
        if ($curl === false) throw new RuntimeException('Billing connection failed', 503);
        $response = '';
        try {
            $options = [
                CURLOPT_HTTPHEADER=>$headers,
                CURLOPT_CONNECTTIMEOUT=>5,
                CURLOPT_TIMEOUT=>15,
                CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_PROTOCOLS=>str_starts_with($url, 'https://') ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
                CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$response): int {
                    if (strlen($response)+strlen($chunk) > 1048576) return 0;
                    $response .= $chunk;
                    return strlen($chunk);
                }
            ];
            if ($body !== null) {
                $options[CURLOPT_POST] = true;
                $options[CURLOPT_POSTFIELDS] = $body;
            } else {
                $options[CURLOPT_HTTPGET] = true;
            }
            if (!curl_setopt_array($curl, $options) || curl_exec($curl) === false) {
                throw new RuntimeException('Billing connection failed', 503);
            }
            return [(int)curl_getinfo($curl, CURLINFO_HTTP_CODE), $response];
        } finally {
            curl_close($curl);
        }
    }
}
