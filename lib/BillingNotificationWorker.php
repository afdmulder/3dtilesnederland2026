<?php
declare(strict_types=1);

require_once __DIR__.'/BillingSubscriptionReconciler.php';

/** Environment-scoped worker; durable inbox, bounded retries, no direct KV writes. */
final class BillingNotificationWorker
{
    private const MAX_ATTEMPTS = 12;

    public static function run(PDO $pdo, callable $fetch, int $limit = 100): array
    {
        return self::process($pdo,$fetch,$limit,null);
    }

    /** Targeted operator/test processing, with identical locking and retry rules. */
    public static function runForAccount(PDO $pdo, callable $fetch, string $uuid, int $limit = 100): array
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$uuid)) {
            throw new InvalidArgumentException('Invalid account UUID');
        }
        return self::process($pdo,$fetch,$limit,$uuid);
    }

    private static function process(PDO $pdo, callable $fetch, int $limit, ?string $uuid): array
    {
        $env = getenv('APP_ENV');
        $local = PHP_SAPI === 'cli' && $env === 'local';
        if ((!$local && !TestAccountRuntime::testWorkerAllowed())
            || $pdo->query('SELECT DATABASE()')->fetchColumn() !== TestAccountRuntime::billingDatabase($env)
            || $pdo->inTransaction()) {
            throw new LogicException('Independent protected CLI worker required');
        }
        $lockName = '3dtilesnederland:'.$env.':billing-notifications';
        if ($limit<1 || $limit>100) throw new InvalidArgumentException('Invalid batch size');
        if ((int)self::query($pdo,'SELECT IS_USED_LOCK(?) = CONNECTION_ID()',[$lockName])->fetchColumn()===1) {
            throw new LogicException('Recursive billing worker');
        }
        $summary=['busy'=>false,'processed'=>0,'retry'=>0,'failed'=>0];
        $lock=self::query($pdo,'SELECT GET_LOCK(?,0)',[$lockName])->fetchColumn();
        if ($lock === null || $lock === false) throw new RuntimeException('Unable to acquire billing worker lock');
        if ((int)$lock!==1) {
            $summary['busy']=true;
            return $summary;
        }

        try {
            // Do not lock rows or open a transaction across external requests.
            // A global advisory lock serializes worker instances.
            $sql="SELECT id,account_uuid,attempts FROM billing_notifications
                WHERE status='pending' AND attempts<".self::MAX_ATTEMPTS."
                  AND next_attempt_at<=UTC_TIMESTAMP()";
            $params=[];
            if ($uuid!==null) {
                $sql.=' AND account_uuid=?';
                $params[]=$uuid;
            }
            $sql.=' ORDER BY id LIMIT '.$limit;
            $rows=self::query($pdo,$sql,$params)->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $id=(int)$row['id'];
                $failure=null;
                try {
                    // Ignore stored subscription_id: it may be historical.
                    $result=BillingSubscriptionReconciler::refresh($pdo,$row['account_uuid'],$fetch);
                    if ($result['quarantined']) $failure='Verified snapshot quarantined';
                } catch (DomainException $e) {
                    $failure='Billing identity or state inconsistent';
                } catch (PDOException $e) {
                    $failure='Database reconciliation failed';
                } catch (RuntimeException $e) {
                    $failure=match ($e->getCode()) {
                        401 => 'Billing authentication failed',
                        404 => 'Billing customer not found',
                        409 => 'Billing reconciliation conflict',
                        default => 'Billing request or reconciliation failed'
                    };
                }
                // Unexpected logic/programming failures leave the event pending
                // and stop the batch, rather than retrying a broken program silently.
                if ($pdo->inTransaction()) throw new LogicException('Billing transaction leaked');
                if ($failure===null) {
                    $stmt=self::query($pdo,"UPDATE billing_notifications
                        SET status='processed',processed_at=UTC_TIMESTAMP(),last_error=NULL
                        WHERE id=? AND status='pending' AND attempts=?",[$id,(int)$row['attempts']]);
                    if ($stmt->rowCount()!==1) throw new RuntimeException('Billing inbox changed; stop worker');
                    $summary['processed']++;
                    continue;
                }

                $attempts=(int)$row['attempts']+1;
                $terminal=$attempts>=self::MAX_ATTEMPTS;
                $delay=min(3600,30*(2**($attempts-1)));
                $stmt=self::query($pdo,"UPDATE billing_notifications
                    SET status=?,attempts=?,last_error=?,next_attempt_at=TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP())
                    WHERE id=? AND status='pending' AND attempts=?",
                    [$terminal?'failed':'pending',$attempts,$failure,$delay,$id,(int)$row['attempts']]);
                if ($stmt->rowCount()!==1) throw new RuntimeException('Billing inbox changed; stop worker');
                $summary[$terminal?'failed':'retry']++;
            }
            return $summary;
        } finally {
            self::query($pdo,'SELECT RELEASE_LOCK(?)',[$lockName])->closeCursor();
        }
    }

    private static function query(PDO $pdo,string $sql,array $args=[]): PDOStatement
    {
        $s=$pdo->prepare($sql);
        $s->execute($args);
        return $s;
    }
}
