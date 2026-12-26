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
            && ($env !== 'test' || $callback === 'false');
    }

    public static function billingReconciliationAllowed(string|false $env, string $sapi, bool $entry,
        string|false $accountEnabled, string $host, string|false $billingEnabled,
        string|false $url, string|false $id, string|false $secret, string|false $callback): bool
    {
        if ($env === 'local') return in_array($sapi, ['cli','cli-server'], true);
        return $env === 'test' && self::allows($env,$sapi,$entry,$accountEnabled,$host)
            && self::billingConfigured($env,$billingEnabled,$url,$id,$secret,$callback);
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
