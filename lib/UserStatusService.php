<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland User Status Management
 *
 ************************************************************************/

require_once __DIR__ . '/AuditLog.php';


final class UserStatusService
{

    /************************************************************************
     *
     * Suspend a user and invalidate all existing sessions
     *
     ************************************************************************/

    public static function suspend(
        PDO $pdo,
        int $userId
    ): bool {

        return self::changeStatus(
            $pdo,
            $userId,
            'active',
            'suspended'
        );
    }


    /************************************************************************
     *
     * Reactivate a suspended user
     *
     ************************************************************************/

    public static function reactivate(
        PDO $pdo,
        int $userId
    ): bool {

        return self::changeStatus(
            $pdo,
            $userId,
            'suspended',
            'active'
        );
    }


    /************************************************************************
     *
     * Change user status within an existing transaction
     *
     ************************************************************************/

    private static function changeStatus(
        PDO $pdo,
        int $userId,
        string $expectedStatus,
        string $targetStatus
    ): bool {

        //--------------------------------------------------
        // Validate transaction and user identifier
        //--------------------------------------------------

        if (!$pdo->inTransaction()) {

            throw new LogicException(
                'Transaction required.'
            );
        }

        if ($userId <= 0) {

            throw new InvalidArgumentException(
                'Invalid user identifier.'
            );
        }


        //--------------------------------------------------
        // Lock user record
        //--------------------------------------------------

        $statement = $pdo->prepare(
            'SELECT
                id,
                uuid,
                status,
                email_verified_at,
                session_version
             FROM users
             WHERE id = ?
             FOR UPDATE'
        );

        $statement->execute([$userId]);

        $user = $statement->fetch();


        //--------------------------------------------------
        // Reject unknown users
        //--------------------------------------------------

        if (!$user) {

            throw new DomainException(
                'User not found.'
            );
        }


        //--------------------------------------------------
        // Ignore repeated status changes
        //--------------------------------------------------

        if ($user['status'] === $targetStatus) {

            return false;
        }


        //--------------------------------------------------
        // Validate status transition
        //--------------------------------------------------

        if ($user['status'] !== $expectedStatus) {

            throw new DomainException(
                'Invalid user status transition.'
            );
        }


        //--------------------------------------------------
        // Require verified email before reactivation
        //--------------------------------------------------

        if (
            $targetStatus === 'active' &&
            $user['email_verified_at'] === null
        ) {

            throw new DomainException(
                'User email is not verified.'
            );
        }


        //--------------------------------------------------
        // Update status and invalidate existing sessions
        //--------------------------------------------------

        if ($targetStatus === 'suspended') {

            $statement = $pdo->prepare(
                "UPDATE users
                 SET
                    status = 'suspended',
                    session_version = session_version + 1
                 WHERE id = ?
                   AND status = 'active'"
            );

            $eventType = 'user.suspended';

        } else {

            //--------------------------------------------------
            // Preserve session version during reactivation
            //--------------------------------------------------

            $statement = $pdo->prepare(
                "UPDATE users
                 SET status = 'active'
                 WHERE id = ?
                   AND status = 'suspended'"
            );

            $eventType = 'user.reactivated';
        }

        $statement->execute([$userId]);

        if ($statement->rowCount() !== 1) {

            throw new RuntimeException(
                'User status update failed.'
            );
        }

        //--------------------------------------------------
        // Permanently invalidate outstanding authentication
        // tokens when suspending a user
        //--------------------------------------------------

        $invalidatedTokenCount = 0;

        if ($targetStatus === 'suspended') {

            $statement = $pdo->prepare(
                "UPDATE auth_tokens
                SET expires_at = UTC_TIMESTAMP()
                WHERE user_id = ?
                AND used_at IS NULL
                AND expires_at > UTC_TIMESTAMP()"
            );

            $statement->execute([$userId]);

            $invalidatedTokenCount = $statement->rowCount();
        }

        //--------------------------------------------------
        // Register audit event within the same transaction
        //--------------------------------------------------

        AuditLog::write(
            eventType: $eventType,
            userId: $userId,
            entityType: 'user',
            entityUuid: $user['uuid'],
            metadata: [
                'previous_status' => $expectedStatus,
                'new_status' => $targetStatus,
                'sessions_invalidated' =>
                    $targetStatus === 'suspended',
                'tokens_invalidated' =>
                    $invalidatedTokenCount
            ],
            pdo: $pdo
        );


        //--------------------------------------------------
        // Status successfully changed
        //--------------------------------------------------

        return true;
    }
}