<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland Audit Logging
 *
 ************************************************************************/

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/ApiRequest.php';


final class AuditLog
{

    /************************************************************************
     *
     * Register audit event
     *
     ************************************************************************/

    public static function write(
        string $eventType,
        ?int $userId = null,
        ?string $entityType = null,
        ?string $entityUuid = null,
        ?array $metadata = null,
        ?PDO $pdo = null
    ): void {

        //--------------------------------------------------
        // Validate event type
        //--------------------------------------------------

        if (
            !preg_match(
                '/^[a-z][a-z0-9_.]{0,99}$/D',
                $eventType
            )
        ) {

            throw new InvalidArgumentException(
                'Invalid audit event type.'
            );
        }


        //--------------------------------------------------
        // Get database connection
        //--------------------------------------------------

        $pdo ??= database_pdo();


        //--------------------------------------------------
        // Encode optional metadata
        //--------------------------------------------------

        $metadataJson = $metadata === null
            ? null
            : json_encode(
                $metadata,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES |
                JSON_THROW_ON_ERROR
            );


        //--------------------------------------------------
        // Prepare audit statement
        //--------------------------------------------------

        $statement = $pdo->prepare(
            'INSERT INTO audit_log (
                user_id,
                event_type,
                entity_type,
                entity_uuid,
                ip_address,
                user_agent,
                metadata
            ) VALUES (
                :user_id,
                :event_type,
                :entity_type,
                :entity_uuid,
                :ip_address,
                :user_agent,
                :metadata
            )'
        );


        //--------------------------------------------------
        // Register event
        //--------------------------------------------------

        $statement->execute([

            'user_id' =>
                $userId,

            'event_type' =>
                $eventType,

            'entity_type' =>
                $entityType,

            'entity_uuid' =>
                $entityUuid,

            'ip_address' =>
                ApiRequest::clientIp(),

            'user_agent' =>
                ApiRequest::userAgent(),

            'metadata' =>
                $metadataJson

        ]);
    }
}