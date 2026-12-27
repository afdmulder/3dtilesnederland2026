<?php
declare(strict_types=1);

/** Separate the existing LOCAL KV scope from the protected TEST CLI worker.
 * No HTTP or production API-key management is enabled here.
 */
final class ApiKeyRuntime
{
    public const ACCOUNT_ID = '998a2a5d38a6403d2b7c5f12b023b5c9';
    public const LOCAL_NAMESPACE = 'fe8156715abd4e98adab85ab9eca8b20';
    public const TEST_NAMESPACE = '7a7fbf3771a544ec8a757aac9d4d7901';

    public static function database(string|false $env): string
    {
        return match ($env) {
            'local' => 'u310942610_3dtiles_local',
            'test' => 'u310942610_3dtiles_test',
            default => throw new LogicException('Invalid synchronization environment.')
        };
    }

    public static function namespaceId(string|false $env): string
    {
        return match ($env) {
            'local' => self::LOCAL_NAMESPACE,
            'test' => self::TEST_NAMESPACE,
            default => throw new LogicException('Invalid synchronization environment.')
        };
    }

    public static function lockName(string|false $env): string
    {
        return match ($env) {
            'local' => '3dtilesnederland:local:api-key-sync',
            'test' => '3dtilesnederland:test:api-key-sync',
            default => throw new LogicException('Invalid synchronization environment.')
        };
    }

    /** Pure validation for offline tests; no network or database access. */
    public static function testSyncAllowed(string $sapi, bool $entry, array $config): bool
    {
        $token = $config['CLOUDFLARE_API_TOKEN'] ?? null;
        return $sapi === 'cli' && $entry
            && ($config['APP_ENV'] ?? null) === 'test'
            && ($config['MIGRATION_ENV'] ?? null) === 'test'
            && ($config['TEST_ACCOUNT_ENABLED'] ?? null) === 'true'
            && ($config['TEST_KEY_SYNC_ENABLED'] ?? null) === 'true'
            && ($config['DB_NAME'] ?? null) === self::database('test')
            && ($config['CLOUDFLARE_ACCOUNT_ID'] ?? null) === self::ACCOUNT_ID
            && ($config['CLOUDFLARE_KV_NAMESPACE_ID'] ?? null) === self::TEST_NAMESPACE
            && ($config['TILESETS_API_BASE_URL'] ?? null) === 'https://api-test.3dtiles.nl'
            && is_string($token) && preg_match('/^[\x21-\x7e]+$/D', $token) === 1;
    }

    public static function testSyncAllowedFromEnv(): bool
    {
        $config = [];
        foreach (['APP_ENV','MIGRATION_ENV','TEST_ACCOUNT_ENABLED','TEST_KEY_SYNC_ENABLED',
                  'DB_NAME','CLOUDFLARE_ACCOUNT_ID','CLOUDFLARE_KV_NAMESPACE_ID',
                  'TILESETS_API_BASE_URL','CLOUDFLARE_API_TOKEN'] as $name) {
            $config[$name] = getenv($name);
        }
        return self::testSyncAllowed(PHP_SAPI,
            defined('TILES_TEST_KEY_SYNC_WORKER') && TILES_TEST_KEY_SYNC_WORKER === true,
            $config);
    }

    public static function syncAllowed(): bool
    {
        return PHP_SAPI === 'cli' &&
            (getenv('APP_ENV') === 'local' || self::testSyncAllowedFromEnv());
    }
}
