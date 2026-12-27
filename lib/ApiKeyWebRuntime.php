<?php
declare(strict_types=1);

require_once __DIR__.'/ApiKeyRuntime.php';
require_once __DIR__.'/TestAccountRuntime.php';

/** HTTP key management is queued SQL only. Never grants CLI/KV access. */
final class ApiKeyWebRuntime
{
    /** Pure config policy, shared by the billing availability signal and key HTTP requests. */
    public static function allows(string $sapi, bool $entry, string $host, array $config): bool
    {
        $env = $config['APP_ENV'] ?? false;
        if ($env === 'local') return $sapi === 'cli-server';
        if ($env !== 'test') return false;
        $token = $config['CLOUDFLARE_API_TOKEN'] ?? null;
        return TestAccountRuntime::allows($env,$sapi,$entry,$config['TEST_ACCOUNT_ENABLED'] ?? false,$host)
            && ($config['TEST_API_KEYS_ENABLED'] ?? null) === 'true'
            && ($config['TEST_KEY_SYNC_ENABLED'] ?? null) === 'true'
            && ($config['DB_NAME'] ?? null) === ApiKeyRuntime::database('test')
            && ($config['CLOUDFLARE_ACCOUNT_ID'] ?? null) === ApiKeyRuntime::ACCOUNT_ID
            && ($config['CLOUDFLARE_KV_NAMESPACE_ID'] ?? null) === ApiKeyRuntime::TEST_NAMESPACE
            && ($config['TILESETS_API_BASE_URL'] ?? null) === 'https://api-test.3dtiles.nl'
            && is_string($token) && preg_match('/^[\x21-\x7e]+$/D', $token) === 1;
    }

    public static function allowed(): bool
    {
        $config = [];
        foreach (['APP_ENV','TEST_ACCOUNT_ENABLED','TEST_API_KEYS_ENABLED','TEST_KEY_SYNC_ENABLED',
                  'DB_NAME','CLOUDFLARE_ACCOUNT_ID','CLOUDFLARE_KV_NAMESPACE_ID',
                  'TILESETS_API_BASE_URL','CLOUDFLARE_API_TOKEN'] as $name) {
            $config[$name] = getenv($name);
        }
        return self::allows(PHP_SAPI,
            defined('TILES_TEST_ENTRYPOINT') && TILES_TEST_ENTRYPOINT === true,
            (string)($_SERVER['HTTP_HOST'] ?? ''), $config);
    }

    public static function entrypointAllowed(string|false $env, bool $dedicatedEntry): bool
    {
        return $env === 'local' || ($env === 'test' && $dedicatedEntry);
    }

    public static function requestAllowed(): bool
    {
        return self::allowed() && self::entrypointAllowed(getenv('APP_ENV'),
            defined('TILES_TEST_KEY_ENTRYPOINT') && TILES_TEST_KEY_ENTRYPOINT === true);
    }

    public static function databaseMatches(string|false $env, mixed $actual): bool
    {
        return in_array($env,['local','test'],true)
            && $actual === ApiKeyRuntime::database($env);
    }
}
