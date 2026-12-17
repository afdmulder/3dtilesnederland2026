<?php

declare(strict_types=1);

final class ApiKeyGenerator
{
    private const KEY_BYTES = 16;
    private const KEY_LENGTH = 22;
    private const PREFIX_LENGTH = 8;

    //--------------------------------------------------
    // Generate a cryptographically secure API key
    //--------------------------------------------------

    public static function generate(): array
    {
        $key = rtrim(
            strtr(
                base64_encode(random_bytes(self::KEY_BYTES)),
                '+/',
                '-_'
            ),
            '='
        );

        return [
            'key' => $key,
            'key_hash' => self::hash($key),
            'key_prefix' => substr($key, 0, self::PREFIX_LENGTH),
        ];
    }

    //--------------------------------------------------
    // Generate the SHA-256 hash of an API key
    //--------------------------------------------------

    public static function hash(string $apiKey): string
    {
        if (!self::isValid($apiKey)) {
            throw new InvalidArgumentException(
                'Invalid API key format.'
            );
        }

        return hash('sha256', $apiKey);
    }

    //--------------------------------------------------
    // Validate the API key format
    //--------------------------------------------------

    public static function isValid(string $apiKey): bool
    {
        return strlen($apiKey) === self::KEY_LENGTH
            && preg_match(
                '/\A[A-Za-z0-9_-]{22}\z/',
                $apiKey
            ) === 1;
    }
}
