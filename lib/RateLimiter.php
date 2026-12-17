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
require_once __DIR__ . '/AuditLog.php';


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
     * Atomically check and register a rate-limited request
     *
     ************************************************************************/

    public static function tryRegisterAttempt(
        string $eventType,
        int $maxAttempts,
        int $windowSeconds,
        ?PDO $pdo = null,
        ?int $userId = null
    ): bool {

        //--------------------------------------------------
        // Validate parameters
        //--------------------------------------------------

        if (
            !preg_match('/^[a-z][a-z0-9_.]{0,99}$/D', $eventType) ||
            $maxAttempts <= 0 ||
            $windowSeconds <= 0
        ) {
            throw new InvalidArgumentException(
                'Invalid rate limit parameters.'
            );
        }

        $ipAddress = ApiRequest::clientIp();

        if ($ipAddress === null) {
            throw new InvalidArgumentException(
                'Invalid client IP address.'
            );
        }

        //--------------------------------------------------
        // Resolve database connection
        //--------------------------------------------------

        $pdo ??= database_pdo();

        if ($pdo->inTransaction()) {
            throw new LogicException(
                'Rate limiting requires an independent transaction.'
            );
        }

        $database = (string) $pdo
            ->query('SELECT DATABASE()')
            ->fetchColumn();

        if ($database === '') {
            throw new RuntimeException(
                'Unable to identify database.'
            );
        }

        //--------------------------------------------------
        // Generate database-specific advisory lock name
        //--------------------------------------------------

        $lockName = '3dt:rl:' . substr(
            hash(
                'sha256',
                $database . '|' .
                $eventType . '|' .
                $ipAddress
            ),
            0,
            56
        );

        //--------------------------------------------------
        // Acquire advisory lock
        //--------------------------------------------------

        $statement = $pdo->prepare(
            'SELECT GET_LOCK(:lock_name, 5)'
        );

        $statement->execute([
            'lock_name' => $lockName
        ]);

        if ((string) $statement->fetchColumn() !== '1') {
            throw new RuntimeException(
                'Unable to acquire rate limit lock.'
            );
        }

        try {

            //--------------------------------------------------
            // Check rate limit
            //--------------------------------------------------

            $pdo->beginTransaction();

            if (
                self::isLimited(
                    $eventType,
                    $ipAddress,
                    $maxAttempts,
                    $windowSeconds,
                    $pdo
                )
            ) {
                $pdo->rollBack();

                return false;
            }

            //--------------------------------------------------
            // Register attempt
            //--------------------------------------------------

            AuditLog::write(
                eventType: $eventType,
                userId: $userId,
                pdo: $pdo
            );

            //--------------------------------------------------
            // Commit before releasing advisory lock
            //--------------------------------------------------

            $pdo->commit();

            return true;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;

        } finally {

            //--------------------------------------------------
            // Always release advisory lock
            //--------------------------------------------------

            $statement = $pdo->prepare(
                'SELECT RELEASE_LOCK(:lock_name)'
            );

            $statement->execute([
                'lock_name' => $lockName
            ]);

            if ((string) $statement->fetchColumn() !== '1') {
                throw new RuntimeException(
                    'Unable to release rate limit lock.'
                );
            }
        }
    }

    /************************************************************************
     *
     * Enforce rate limit and register request atomically
     *
     ************************************************************************/

    public static function enforceAndRegister(
        string $eventType,
        int $maxAttempts,
        int $windowSeconds,
        ?PDO $pdo = null,
        ?int $userId = null
    ): void {

        //--------------------------------------------------
        // Validate client IP address
        //--------------------------------------------------

        if (ApiRequest::clientIp() === null) {

            ApiResponse::error(
                'INVALID_CLIENT_IP',
                'Unable to identify client IP address.',
                400
            );
        }

        //--------------------------------------------------
        // Atomically check and register attempt
        //--------------------------------------------------

        if (
            !self::tryRegisterAttempt(
                $eventType,
                $maxAttempts,
                $windowSeconds,
                $pdo,
                $userId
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