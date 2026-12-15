<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland Rate Limiter
 *
 ************************************************************************/

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/ApiRequest.php';
require_once __DIR__ . '/ApiResponse.php';


final class RateLimiter
{

    /************************************************************************
     *
     * Count recent events for an IP address
     *
     ************************************************************************/

    public static function countRecent(
        string $eventType,
        string $ipAddress,
        int $windowSeconds,
        ?PDO $pdo = null
    ): int {

        //--------------------------------------------------
        // Validate parameters
        //--------------------------------------------------

        if (
            !preg_match(
                '/^[a-z][a-z0-9_.]{0,99}$/D',
                $eventType
            )
        ) {

            throw new InvalidArgumentException(
                'Invalid event type.'
            );
        }

        if (
            !filter_var(
                $ipAddress,
                FILTER_VALIDATE_IP
            )
        ) {

            throw new InvalidArgumentException(
                'Invalid IP address.'
            );
        }

        if ($windowSeconds <= 0) {

            throw new InvalidArgumentException(
                'Invalid rate limit window.'
            );
        }


        //--------------------------------------------------
        // Get database connection
        //--------------------------------------------------

        $pdo ??= database_pdo();


        //--------------------------------------------------
        // Count recent audit events
        //--------------------------------------------------

        $statement = $pdo->prepare(
            'SELECT COUNT(*)
             FROM audit_log
             WHERE event_type = :event_type
               AND ip_address = :ip_address
               AND created_at >= TIMESTAMPADD(
                   SECOND,
                   :window_offset,
                   UTC_TIMESTAMP()
               )'
        );

        $statement->bindValue(
            ':event_type',
            $eventType,
            PDO::PARAM_STR
        );

        $statement->bindValue(
            ':ip_address',
            $ipAddress,
            PDO::PARAM_STR
        );

        $statement->bindValue(
            ':window_offset',
            -$windowSeconds,
            PDO::PARAM_INT
        );

        $statement->execute();

        return (int) $statement->fetchColumn();
    }


    /************************************************************************
     *
     * Check whether rate limit has been reached
     *
     ************************************************************************/

    public static function isLimited(
        string $eventType,
        string $ipAddress,
        int $maxAttempts,
        int $windowSeconds,
        ?PDO $pdo = null
    ): bool {

        if ($maxAttempts <= 0) {

            throw new InvalidArgumentException(
                'Invalid maximum number of attempts.'
            );
        }

        return self::countRecent(
            $eventType,
            $ipAddress,
            $windowSeconds,
            $pdo
        ) >= $maxAttempts;
    }


    /************************************************************************
     *
     * Enforce rate limit for current request
     *
     ************************************************************************/

    public static function enforce(
        string $eventType,
        int $maxAttempts,
        int $windowSeconds,
        ?PDO $pdo = null
    ): void {

        //--------------------------------------------------
        // Resolve client IP address
        //--------------------------------------------------

        $ipAddress = ApiRequest::clientIp();

        if ($ipAddress === null) {

            ApiResponse::error(
                'INVALID_CLIENT_IP',
                'Unable to identify client IP address.',
                400
            );
        }


        //--------------------------------------------------
        // Check rate limit
        //--------------------------------------------------

        if (
            self::isLimited(
                $eventType,
                $ipAddress,
                $maxAttempts,
                $windowSeconds,
                $pdo
            )
        ) {

            header(
                'Retry-After: ' . $windowSeconds
            );

            ApiResponse::error(
                'RATE_LIMIT_EXCEEDED',
                'Too many requests. Please try again later.',
                429
            );
        }
    }
}