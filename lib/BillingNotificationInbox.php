<?php
declare(strict_types=1);
require_once __DIR__.'/TestAccountRuntime.php';

/** Authenticated wake-up notices, not authoritative subscription snapshots. */
final class BillingNotificationInbox
{
    public const MAX_BODY_BYTES = 65536;
    private const MAX_SKEW = 300;

    /**
     * Verify the exact raw body and extract only the identity and digest needed
     * for deduplication. Never use callback data itself to grant entitlements.
     */
    public static function verify(
        string $raw, string $timestamp, string $signature, string $secret, int $now
    ): array {
        if (!preg_match('/^[a-f0-9]{64}$/D', $secret)) {
            throw new RuntimeException('Billing callback not configured', 503);
        }
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            throw new RuntimeException('Callback too large', 413);
        }
        if (!preg_match('/^[1-9][0-9]{0,11}$/D', $timestamp)
            || abs($now-(int)$timestamp) > self::MAX_SKEW
            || !preg_match('/^[a-f0-9]{64}$/D', $signature)
            || !hash_equals(hash_hmac('sha256',$timestamp.'.'.$raw,$secret),$signature)) {
            throw new RuntimeException('Invalid callback authentication', 401);
        }

        try {
            $data = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid callback JSON', 400);
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new RuntimeException('Invalid callback body', 400);
        }
        $event = $data['event_id'] ?? null;
        $account = $data['external_user_id'] ?? null;
        $subscription = $data['subscription_id'] ?? null;
        if (!is_string($event) || !preg_match('/^evt_[A-Za-z0-9_]{1,124}$/D', $event)
            || !is_string($account) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $account)
            || !is_string($subscription) || !preg_match('/^sub_[A-Za-z0-9_]{1,251}$/D', $subscription)) {
            throw new RuntimeException('Invalid callback identifiers', 400);
        }
        return ['event_id'=>$event,'account_uuid'=>$account,'subscription_id'=>$subscription,
            'payload_hash'=>hash('sha256',$raw)];
    }

    /**
     * Atomic autocommit insert. Accept true duplicates, not conflicting reuse of
     * an event ID. Only an authorized LOCAL or TEST runtime may persist notices.
     */
    public static function accept(
        PDO $pdo, string $raw, string $timestamp, string $signature, string $secret, int $now
    ): bool {
        $event = self::verify($raw,$timestamp,$signature,$secret,$now);
        $env = getenv('APP_ENV');
        $local = $env === 'local' && in_array(PHP_SAPI,['cli','cli-server'],true);
        if ((!$local && !TestAccountRuntime::testCallbackAllowedFromEnv())
            || $pdo->query('SELECT DATABASE()')->fetchColumn() !== TestAccountRuntime::billingDatabase($env)
            || $pdo->inTransaction()) {
            throw new LogicException('Independent protected database connection required');
        }

        try {
            $stmt=$pdo->prepare('INSERT INTO billing_notifications
                (event_id,account_uuid,subscription_id,payload_hash) VALUES (?,?,?,?)');
            $stmt->execute(array_values($event));
            return true;
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1]??0)!==1062) throw $e;
        }

        $stmt=$pdo->prepare('SELECT account_uuid,subscription_id,payload_hash
            FROM billing_notifications WHERE event_id=?');
        $stmt->execute([$event['event_id']]);
        $existing=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing || $existing['account_uuid']!==$event['account_uuid']
            || $existing['subscription_id']!==$event['subscription_id']
            || !hash_equals($existing['payload_hash'],$event['payload_hash'])) {
            throw new RuntimeException('Conflicting billing event',409);
        }
        return false;
    }
}
