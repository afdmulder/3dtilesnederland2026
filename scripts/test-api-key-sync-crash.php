<?php
declare(strict_types=1);

//--------------------------------------------------
// Require CLI and explicit LOCAL database
//--------------------------------------------------
if (PHP_SAPI !== 'cli' || getenv('MIGRATION_ENV') !== 'local') { exit(1); }
ini_set('zend.exception_ignore_args', '1');
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../lib/Uuid.php';
require_once __DIR__.'/../lib/ApiKeySyncService.php';
$pdo=database_pdo();
if (getenv('APP_ENV') !== 'local' || $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'u310942610_3dtiles_local' || $pdo->getAttribute(PDO::ATTR_PERSISTENT)) { exit(1); }
function run(PDO $pdo,string $sql,array $args=[]): PDOStatement { $s=$pdo->prepare($sql); $s->execute($args); return $s; }
function queue(PDO $pdo): array { return $pdo->query('SELECT * FROM api_key_sync_queue ORDER BY id')->fetchAll(PDO::FETCH_ASSOC); }

//--------------------------------------------------
// Independent worker process
//--------------------------------------------------
if (($argv[1]??'')==='--worker') {
    try {
        $id=(int)($argv[2]??0); $worker=$argv[3]??'';
        if (!ApiKeySyncService::acquireSyncLock($pdo)) { throw new RuntimeException('Lock unavailable.'); }
        $rows=queue($pdo);
        if (count($rows)!==1 || (int)$rows[0]['id']!==$id || $rows[0]['status']!=='pending') { throw new RuntimeException('Unexpected queue.'); }
        $job=ApiKeySyncService::claimNextJob($pdo,$worker);
        if ($job===null || $job['id']!==$id) { throw new RuntimeException('Unexpected claim.'); }
        echo 'READY '. $pdo->query('SELECT CONNECTION_ID()')->fetchColumn().PHP_EOL; fflush(STDOUT);
        // Wait for the parent to terminate this process.
        fgets(STDIN);
        exit(0);
    } catch (Throwable $e) { fwrite(STDERR,'Worker failure: '.get_class($e).PHP_EOL); exit(1); }
}
$passed=$failed=0; $label='Initialization';
function check(bool $ok,string $name): void { global $passed,$label; $label=$name; if (!$ok) { throw new RuntimeException('Assertion failed.'); } ++$passed; echo "[PASS] $name\n"; }
$tag='sync_crash_'.bin2hex(random_bytes(12));
$a=$k=$id=0; $committed=$locked=false; $process=null; $pipes=[];
try {
    check(ApiKeySyncService::acquireSyncLock($pdo),'Initial exclusive lock acquired'); $locked=true;
    check(queue($pdo)===[],'Permanent LOCAL queue empty');
    //--------------------------------------------------
    // Create committed fixtures (real foreign keys)
    //--------------------------------------------------
    $pdo->beginTransaction();
    run($pdo,"INSERT INTO accounts (uuid,name,account_type,status) VALUES (?,?,'personal','active')",[Uuid::v4(),$tag]);
    $a=(int)$pdo->lastInsertId();
    $hash=hash('sha256',random_bytes(32));
    run($pdo,"INSERT INTO api_keys (uuid,account_id,name,key_hash,key_prefix,status,sync_version) VALUES (?,?,?,?,?,'active',1)",[Uuid::v4(),$a,$tag,$hash,substr($hash,0,8)]);
    $k=(int)$pdo->lastInsertId();
    run($pdo,"INSERT INTO api_key_sync_queue (api_key_id,sync_version,status,next_attempt_at) VALUES (?,1,'pending',UTC_TIMESTAMP())",[$k]);
    $id=(int)$pdo->lastInsertId();
    $pdo->commit(); $committed=true; echo 'Fixture tag: '.$tag.PHP_EOL;
    $key=run($pdo,'SELECT * FROM api_keys WHERE id=?',[$k])->fetch();
    ApiKeySyncService::releaseSyncLock($pdo); $locked=false;
    $process=proc_open([PHP_BINARY,__FILE__,'--worker',(string)$id,$tag.'-a'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) { throw new RuntimeException('Worker startup failed.'); }
    stream_set_timeout($pipes[1],60); $ready=fgets($pipes[1]);
    check(is_string($ready) && preg_match('/^READY ([0-9]+)$/D',trim($ready),$m)===1 && $m[1] !== (string)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),'Independent worker claimed job');
    $rows=queue($pdo);
    check(count($rows)===1 && (int)$rows[0]['id']===$id && $rows[0]['status']==='processing' && (int)$rows[0]['attempts']===1 && $rows[0]['locked_by']===$tag.'-a' && $rows[0]['locked_at']!==null,'Committed processing state visible');
    $before=$rows[0];
    check(!ApiKeySyncService::acquireSyncLock($pdo),'Second worker excluded');
    //--------------------------------------------------
    // Force termination without releasing the lock
    //--------------------------------------------------
    check(proc_terminate($process,9),'Worker termination requested');
    $deadline=microtime(true)+15;
    do { $status=proc_get_status($process); if (!$status['running']) { break; } usleep(100000); } while (microtime(true)<$deadline);
    check(!$status['running'] && $status['signaled'] && $status['termsig']===9,'Worker terminated by SIGKILL');
    $deadline=microtime(true)+30;
    do { $locked=ApiKeySyncService::acquireSyncLock($pdo); if ($locked) { break; } usleep(200000); } while (microtime(true)<$deadline);
    check($locked,'Lock automatically released after crash');
    check(queue($pdo)===[$before],'Interrupted job persisted unchanged');
    //--------------------------------------------------
    // Recover and reclaim only the isolated fixture
    //--------------------------------------------------
    check(ApiKeySyncService::recoverInterruptedJobs($pdo)===1,'Exactly one interrupted job recovered');
    $rows=queue($pdo); $r=$rows[0];
    check(count($rows)===1 && (int)$r['id']===$id && $r['status']==='pending' && (int)$r['attempts']===1 && $r['locked_by']===null && $r['locked_at']===null && $r['completed_at']===null && $r['last_error']==='Synchronization interrupted.','Recovered queue administration');
    check($r['next_attempt_at'] <= $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn(),'Recovered job immediately available');
    $job=ApiKeySyncService::claimNextJob($pdo,$tag.'-b');
    check($job!==null && $job['id']===$id && $job['attempts']===2,'Second worker reclaims job');
    $r=run($pdo,'SELECT * FROM api_key_sync_queue WHERE id=?',[$id])->fetch();
    check($r['status']==='processing' && $r['locked_by']===$tag.'-b' && (int)$r['attempts']===2,'New worker ownership persisted');
    check(run($pdo,'SELECT * FROM api_keys WHERE id=?',[$k])->fetch()===$key,'API key unchanged');
    check(!$pdo->inTransaction() && ApiKeySyncService::ownsSyncLock($pdo),'Transaction closed and lock retained');
} catch (Throwable $e) { ++$failed; echo '[FAIL] '.$label.' ('.get_class($e).' code='.$e->getCode().' line='.$e->getLine().')'.PHP_EOL; }
finally {
    if (is_resource($process)) { if (proc_get_status($process)['running']) { proc_terminate($process,9); } foreach ($pipes as $pipe) { fclose($pipe); } proc_close($process); }
    try {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        if ($committed) {
            if (!$locked) { $deadline=microtime(true)+30; do { $locked=ApiKeySyncService::acquireSyncLock($pdo); if ($locked) { break; } usleep(200000); } while (microtime(true)<$deadline); }
            if (!$locked) { throw new RuntimeException('Cleanup lock unavailable.'); }
            $pdo->beginTransaction();
            if ((int)run($pdo,'SELECT COUNT(*) FROM accounts WHERE id=? AND name=?',[$a,$tag])->fetchColumn()!==1 || (int)run($pdo,'SELECT COUNT(*) FROM api_keys WHERE id=? AND account_id=? AND name=?',[$k,$a,$tag])->fetchColumn()!==1) { throw new RuntimeException('Fixture identity mismatch.'); }
            run($pdo,'DELETE FROM api_key_sync_queue WHERE id=? AND api_key_id=?',[$id,$k]);
            run($pdo,'DELETE FROM api_keys WHERE id=? AND account_id=? AND name=?',[$k,$a,$tag]);
            run($pdo,'DELETE FROM accounts WHERE id=? AND name=?',[$a,$tag]);
            $pdo->commit();
            check((int)run($pdo,'SELECT COUNT(*) FROM api_key_sync_queue WHERE id=?',[$id])->fetchColumn()===0 && (int)run($pdo,'SELECT COUNT(*) FROM api_keys WHERE id=?',[$k])->fetchColumn()===0 && (int)run($pdo,'SELECT COUNT(*) FROM accounts WHERE id=?',[$a])->fetchColumn()===0,'Fixture cleanup committed and verified');
        }
    } catch (Throwable $e) { ++$failed; if ($pdo->inTransaction()) { $pdo->rollBack(); } echo '[ERROR] Cleanup failed; fixture tag: '.$tag.PHP_EOL; }
    if ($locked) { try { ApiKeySyncService::releaseSyncLock($pdo); check(!ApiKeySyncService::ownsSyncLock($pdo),'Exclusive lock released'); } catch (Throwable $e) { ++$failed; echo '[ERROR] Lock release failed'.PHP_EOL; } }
}
echo "\nPassed: $passed\nFailed: $failed\nResult: ".($failed===0?'OK':'FAILED').PHP_EOL;
exit($failed===0?0:1);
