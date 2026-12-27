<?php
declare(strict_types=1);

/** Account endpoints only: never enable production via this development gate. */
final class TestAccountRuntime
{
    public static function allows(string|false $env, string $sapi, bool $entry,
        string|false $enabled, string $host): bool
    {
        return ($env === 'local' && $sapi === 'cli-server') ||
            ($env === 'test' && in_array($sapi, ['litespeed','fpm-fcgi','cgi-fcgi','apache2handler'], true)
             && $entry && $enabled === 'true' && strtolower($host) === 'test.3dtilesnederland.nl');
    }

    public static function allowed(): bool
    {
        return self::allows(getenv('APP_ENV'), PHP_SAPI,
            defined('TILES_TEST_ENTRYPOINT') && TILES_TEST_ENTRYPOINT === true,
            getenv('TEST_ACCOUNT_ENABLED'), (string)($_SERVER['HTTP_HOST'] ?? ''));
    }

    /** Billing HTTP uses the identical protected account runtime. */
    public static function billingDatabase(string|false $env): string
    {
        return match ($env) {
            'local' => 'u310942610_3dtiles_local',
            'test' => 'u310942610_3dtiles_test',
            default => throw new LogicException('Billing environment unavailable')
        };
    }

    public static function billingClientId(string|false $env): string
    {
        return match ($env) {
            'local' => '3dtilesnederland-local',
            'prod' => '3dtilesnederland',
            'test' => '3dtilesnederland-test',
            default => throw new LogicException('Billing environment unavailable')
        };
    }

    public static function billingConfigured(string|false $env, string|false $enabled,
        string|false $url, string|false $id, string|false $secret, string|false $callback): bool
    {
        return in_array($env, ['local','test'], true)
            && $enabled === 'true'
            && rtrim($url ?: '', '/') === 'https://billing-test.urbanpixels.nl/api/v1'
            && $id === self::billingClientId($env)
            && is_string($secret) && preg_match('/^[\x21-\x7e]+$/D', $secret) === 1
            && ($env !== 'test' || in_array($callback, ['false','true'], true));
    }

    public static function billingReconciliationAllowed(string|false $env, string $sapi, bool $entry,
        string|false $accountEnabled, string $host, string|false $billingEnabled,
        string|false $url, string|false $id, string|false $secret, string|false $callback,
        bool $worker = false, string|false $callbackSecret = false): bool
    {
        if ($env === 'local') return in_array($sapi, ['cli','cli-server'], true);
        if ($sapi === 'cli') {
            return $worker && self::testCallbackConfigured($env,$accountEnabled,$billingEnabled,
                $url,$id,$secret,$callback,$callbackSecret);
        }
        return $env === 'test' && self::allows($env,$sapi,$entry,$accountEnabled,$host)
            && self::billingConfigured($env,$billingEnabled,$url,$id,$secret,$callback);
    }

    /** Shared, fail-closed config for the TEST receiver and private CLI worker. */
    public static function testCallbackConfigured(string|false $env, string|false $accountEnabled,
        string|false $billingEnabled, string|false $url, string|false $id,
        string|false $secret, string|false $callback, string|false $callbackSecret): bool
    {
        return $env === 'test' && $accountEnabled === 'true' && $callback === 'true'
            && self::billingConfigured($env,$billingEnabled,$url,$id,$secret,$callback)
            && is_string($callbackSecret) && preg_match('/^[a-f0-9]{64}$/D', $callbackSecret) === 1;
    }

    public static function testCallbackAllowed(string|false $env, string $sapi, bool $entry,
        string|false $accountEnabled, string $host, string|false $billingEnabled,
        string|false $url, string|false $id, string|false $secret, string|false $callback,
        string|false $callbackSecret): bool
    {
        return self::allows($env,$sapi,$entry,$accountEnabled,$host)
            && self::testCallbackConfigured($env,$accountEnabled,$billingEnabled,$url,$id,$secret,$callback,$callbackSecret);
    }

    public static function testCallbackConfiguredFromEnv(): bool
    {
        return self::testCallbackConfigured(getenv('APP_ENV'),getenv('TEST_ACCOUNT_ENABLED'),
            getenv('BILLING_ENABLED'),getenv('BILLING_API_URL'),getenv('BILLING_CLIENT_ID'),
            getenv('BILLING_CLIENT_SECRET'),getenv('BILLING_CALLBACK_ENABLED'),getenv('BILLING_CALLBACK_SECRET'));
    }

    public static function testCallbackAllowedFromEnv(): bool
    {
        return self::testCallbackAllowed(getenv('APP_ENV'),PHP_SAPI,
            defined('TILES_TEST_BILLING_CALLBACK_ENTRYPOINT') && TILES_TEST_BILLING_CALLBACK_ENTRYPOINT === true,
            getenv('TEST_ACCOUNT_ENABLED'),(string)($_SERVER['HTTP_HOST'] ?? ''),
            getenv('BILLING_ENABLED'),getenv('BILLING_API_URL'),getenv('BILLING_CLIENT_ID'),
            getenv('BILLING_CLIENT_SECRET'),getenv('BILLING_CALLBACK_ENABLED'),getenv('BILLING_CALLBACK_SECRET'));
    }

    public static function testWorkerAllowed(): bool
    {
        return PHP_SAPI === 'cli'
            && defined('TILES_TEST_BILLING_WORKER') && TILES_TEST_BILLING_WORKER === true
            && self::testCallbackConfiguredFromEnv();
    }

    public static function googleConfig(string|false $env, string $sapi, bool $entry,
        string|false $accountEnabled, string $host, string|false $googleEnabled,
        string|false $id, string|false $secret, string|false $redirect): array
    {
        if (!self::allows($env, $sapi, $entry, $accountEnabled, $host) || $googleEnabled !== 'true') {
            throw new DomainException('Google authentication unavailable.');
        }
        $expected = match ($env) {
            'local' => 'http://127.0.0.1:8080/api/account/google-callback.php',
            'test' => 'https://test.3dtilesnederland.nl/api/account/google-callback.php',
            default => throw new DomainException('Google authentication unavailable.')
        };
        if ($id === false || trim($id) === '' || $secret === false || trim($secret) === '' || $redirect !== $expected) {
            throw new RuntimeException('Invalid Google configuration.');
        }
        return ['id'=>$id, 'secret'=>$secret, 'redirect'=>$redirect];
    }

    public static function accountUrl(string $endpoint, string $token): string
    {
        if (!self::allowed()) throw new LogicException('Account HTTP environment unavailable');
        return self::link(getenv('APP_ENV'), $endpoint, $token);
    }

    public static function link(string|false $env, string $endpoint, string $token): string
    {
        $base = match ($env) {
            'local' => 'http://127.0.0.1:8080',
            'test' => 'https://test.3dtilesnederland.nl',
            default => throw new LogicException('Invalid account URL environment')
        };
        if (!in_array($endpoint, ['verify-email','reset-password'], true)
            || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new InvalidArgumentException('Invalid account link');
        }
        return $base . '/api/account/' . $endpoint . '.php#token=' . $token;
    }
}
