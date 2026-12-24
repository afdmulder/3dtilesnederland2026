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
