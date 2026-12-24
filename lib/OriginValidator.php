<?php

declare(strict_types=1);

final class OriginValidator
{
    private const MAX_ORIGIN_LENGTH = 512;


    /************************************************************************
     *
     * Validate and normalize an origin
     *
     ************************************************************************/

    public static function normalize(
        string $origin
    ): string {

        //--------------------------------------------------
        // Validate input
        //--------------------------------------------------

        $origin = trim($origin, ' ');

        if (
            $origin === ''
            || strlen($origin) > self::MAX_ORIGIN_LENGTH
            || preg_match('/[^\x21-\x7E]/', $origin)
        ) {

            throw new InvalidArgumentException(
                'Invalid origin.'
            );
        }


        //--------------------------------------------------
        // Extract scheme, host and optional port
        //--------------------------------------------------

        if (!preg_match(
            '~\A(https?)://(\[::1\]|[a-z0-9.-]+)(?::([0-9]{1,5}))?/?\z~i',
            $origin,
            $matches
        )) {

            throw new InvalidArgumentException(
                'Invalid origin format.'
            );
        }

        $scheme = strtolower($matches[1]);
        $host = strtolower($matches[2]);

        $port = isset($matches[3])
            ? (int) $matches[3]
            : null;


        //--------------------------------------------------
        // Identify supported local development hosts
        //--------------------------------------------------

        $isLocal = in_array(
            $host,
            [
                'localhost',
                '127.0.0.1',
                '[::1]',
            ],
            true
        );


        //--------------------------------------------------
        // Validate public hostname
        //--------------------------------------------------

        if (!$isLocal) {

            if (
                strlen($host) > 253
                || !str_contains($host, '.')
                || !filter_var(
                    $host,
                    FILTER_VALIDATE_DOMAIN,
                    FILTER_FLAG_HOSTNAME
                )
                || !preg_match(
                    '/\.[a-z][a-z0-9-]*\z/',
                    $host
                )
            ) {

                throw new InvalidArgumentException(
                    'Invalid origin hostname.'
                );
            }
        }


        //--------------------------------------------------
        // Require HTTPS except for local development
        //--------------------------------------------------

        if ($scheme === 'http' && !$isLocal) {

            throw new InvalidArgumentException(
                'HTTPS is required for non-local origins.'
            );
        }


        //--------------------------------------------------
        // Validate optional port
        //--------------------------------------------------

        if (
            $port !== null
            && ($port < 1 || $port > 65535)
        ) {

            throw new InvalidArgumentException(
                'Invalid origin port.'
            );
        }


        //--------------------------------------------------
        // Remove default ports
        //--------------------------------------------------

        if (
            ($scheme === 'https' && $port === 443)
            || ($scheme === 'http' && $port === 80)
        ) {

            $port = null;
        }


        //--------------------------------------------------
        // Return canonical origin
        //--------------------------------------------------

        return $scheme
            . '://'
            . $host
            . ($port !== null ? ':' . $port : '');
    }


    /************************************************************************
     *
     * Check whether an origin is valid
     *
     ************************************************************************/

    public static function isValid(
        string $origin
    ): bool {

        try {

            self::normalize($origin);

            return true;

        } catch (InvalidArgumentException $exception) {

            return false;
        }
    }


    /************************************************************************
     *
     * Retrieve predefined development origins
     *
     ************************************************************************/

    public static function getPresets(): array
    {
        return [
            [
                'code' => 'cesium_sandcastle',
                'name' => 'Cesium Sandcastle',
                'origin' => 'https://sandcastle.cesium.com',
            ],
            [
                'code' => '3dcitytour',
                'name' => '3DCityTour',
                'origin' => 'https://3dcitytour.nl',
            ],
            [
                'code' => 'localhost',
                'name' => 'Localhost',
                'origin' => 'http://localhost',
            ],
            [
                'code' => 'localhost_vite',
                'name' => 'Localhost - Vite',
                'origin' => 'http://localhost:5173',
            ],
            [
                'code' => 'localhost_8080',
                'name' => 'Localhost - Development',
                'origin' => 'http://localhost:8080',
            ],
            [
                'code' => 'localhost_3000',
                'name' => 'Localhost - Development (3000)',
                'origin' => 'http://localhost:3000',
            ],
        ];
    }
}