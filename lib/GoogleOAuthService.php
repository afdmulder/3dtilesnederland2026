<?php
declare(strict_types=1);
final class GoogleOAuthService
{
    //--------------------------------------------------
    // Single-use browser-bound authorization transaction
    //--------------------------------------------------
    public static function begin(array $config, array $context): string
    {
        $state = bin2hex(random_bytes(32));
        $nonce = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $_SESSION['google_oauth'] = ['state'=>$state,'nonce'=>$nonce,'verifier'=>$verifier,'expires'=>time()+300,'context'=>$context];
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id'=>$config['id'],'redirect_uri'=>$config['redirect'],'response_type'=>'code',
            'scope'=>'openid email profile','state'=>$state,'nonce'=>$nonce,
            'code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'='),
            'code_challenge_method'=>'S256','prompt'=>'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }
    //--------------------------------------------------
    // Validate and consume authorization transaction
    //--------------------------------------------------

    public static function consume(mixed $state): array
    {
        $tx = $_SESSION['google_oauth'] ?? null;

        //--------------------------------------------------
        // Validate transaction availability
        //--------------------------------------------------

        if (!is_array($tx)) {

            throw new DomainException(
                'Invalid authorization transaction.'
            );
        }

        //--------------------------------------------------
        // Remove expired authorization transactions
        //--------------------------------------------------

        if ($tx['expires'] <= time()) {

            unset($_SESSION['google_oauth']);

            throw new DomainException(
                'Invalid authorization transaction.'
            );
        }

        //--------------------------------------------------
        // Validate state without destroying the transaction
        //--------------------------------------------------

        if (
            !is_string($state) ||
            !hash_equals($tx['state'], $state)
        ) {

            throw new DomainException(
                'Invalid authorization transaction.'
            );
        }

        //--------------------------------------------------
        // Consume successfully validated transaction
        //--------------------------------------------------

        unset($_SESSION['google_oauth']);

        return $tx;
    }
    //--------------------------------------------------
    // Validate Google identity claims
    //--------------------------------------------------

    public static function claims(
        array $claims,
        string $clientId,
        string $nonce
    ): array
    {
        //--------------------------------------------------
        // Validate required identity claims
        //--------------------------------------------------

        if (
            !in_array(
                $claims['iss'] ?? null,
                [
                    'accounts.google.com',
                    'https://accounts.google.com'
                ],
                true
            ) ||
            ($claims['aud'] ?? null) !== $clientId ||
            (
                isset($claims['azp']) &&
                $claims['azp'] !== $clientId
            ) ||
            !is_int($claims['exp'] ?? null) ||
            $claims['exp'] <= time() ||
            !is_string($claims['nonce'] ?? null) ||
            !hash_equals($nonce, $claims['nonce']) ||
            ($claims['email_verified'] ?? null) !== true ||
            !is_string($claims['sub'] ?? null) ||
            !preg_match('/^[0-9]{1,255}$/D', $claims['sub']) ||
            !is_string($claims['email'] ?? null) ||
            strlen($claims['email']) > 255 ||
            !filter_var($claims['email'], FILTER_VALIDATE_EMAIL)
        ) {

            throw new DomainException(
                'Invalid Google identity.'
            );
        }

        //--------------------------------------------------
        // Require Google-authoritative email addresses
        //--------------------------------------------------

        $email = strtolower($claims['email']);

        $isGmail = str_ends_with($email, '@gmail.com');

        $isGoogleWorkspace =
            is_string($claims['hd'] ?? null) &&
            trim($claims['hd']) !== '';

        if (!$isGmail && !$isGoogleWorkspace) {

            throw new DomainException(
                'Google is not authoritative for this email address.'
            );
        }

        //--------------------------------------------------
        // Normalize display name
        //--------------------------------------------------

        $name = is_string($claims['name'] ?? null)
            ? trim($claims['name'])
            : '';

        if (
            $name === '' ||
            !mb_check_encoding($name, 'UTF-8') ||
            preg_match('/[\x00-\x1f\x7f]/', $name)
        ) {

            $name = 'Google user';
        }

        //--------------------------------------------------
        // Return validated identity
        //--------------------------------------------------

        return [
            'sub'   => $claims['sub'],
            'email' => $email,
            'name'  => mb_substr($name, 0, 150)
        ];
    }
    public static function exchange(array $config, array $tx, string $code): array
    {
        require_once __DIR__.'/../vendor/autoload.php';
        $client = new Google\Client(['client_id'=>$config['id'],'client_secret'=>$config['secret'],'redirect_uri'=>$config['redirect']]);
        $client->setHttpClient(new GuzzleHttp\Client(['timeout'=>15,'connect_timeout'=>5]));
        $token = $client->fetchAccessTokenWithAuthCode($code,$tx['verifier']);
        if (!is_string($token['id_token']??null) || isset($token['error'])) throw new DomainException('Google exchange failed.');
        $claims = $client->verifyIdToken($token['id_token']);
        if (!is_array($claims)) throw new DomainException('Invalid ID token.');
        return self::claims($claims,$config['id'],$tx['nonce']);
    }
}
