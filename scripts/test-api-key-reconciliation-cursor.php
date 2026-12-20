<?php
declare(strict_types=1);

//--------------------------------------------------
// Test the unmodified worker in an isolated sandbox
//--------------------------------------------------
if (PHP_SAPI !== 'cli' || getenv('MIGRATION_ENV') !== 'local') { exit(1); }
$root = sys_get_temp_dir().'/reconcile-cursor-'.bin2hex(random_bytes(12));
$passed = 0;
$failed = 0;
function check(bool $ok, string $label): void {
    global $passed, $failed;
    if ($ok) { ++$passed; echo "[PASS] $label\n"; }
    else { ++$failed; echo "[FAIL] $label\n"; }
}
function removeTree(string $dir): void {
    foreach (new FilesystemIterator($dir) as $entry) {
        if ($entry->isDir() && !$entry->isLink()) { removeTree($entry->getPathname()); }
        else { unlink($entry->getPathname()); }
    }
    rmdir($dir);
}
try {
    mkdir($root, 0700);
    foreach (['scripts','config','lib','home'] as $dir) { mkdir($root.'/'.$dir,0700); }
    if (!copy(__DIR__.'/reconcile-api-keys.php',$root.'/scripts/reconcile-api-keys.php')) { throw new RuntimeException('Copy failed.'); }
    file_put_contents($root.'/config/database.php', <<<'STUB'
<?php
putenv('APP_ENV=local');
class FakeStatement {
    private array $ids = [];
    public function execute(array $args): void {
        $ids = json_decode(getenv('FIXTURE_IDS'),true,512,JSON_THROW_ON_ERROR);
        $this->ids = array_slice(array_values(array_filter($ids,fn($id)=>$id>$args[0])),0,100);
    }
    public function fetchAll(int $mode): array { return $this->ids; }
    public function closeCursor(): void {}
    public function fetchColumn(): string { return 'u310942610_3dtiles_local'; }
}
class FakeDatabase {
    public function query(string $sql): FakeStatement { if ($sql !== 'SELECT DATABASE()') throw new LogicException(); return new FakeStatement(); }
    public function prepare(string $sql): FakeStatement { if ($sql !== 'SELECT id FROM api_keys WHERE id > ? ORDER BY id LIMIT 100') throw new LogicException(); return new FakeStatement(); }
}
function database_pdo(): FakeDatabase { return new FakeDatabase(); }
STUB);
    file_put_contents($root.'/lib/ApiKeySyncService.php', <<<'STUB'
<?php
class CloudflareKvService {}
class ApiKeySyncService {
    public static function acquireSyncLock($pdo): bool { return true; }
    public static function releaseSyncLock($pdo): void {}
    public static function inspectSynchronization($pdo,$kv,int $id): array {
        file_put_contents(getenv('FIXTURE_LOG'),$id."\n",FILE_APPEND);
        if ((string)$id === getenv('FAIL_ID')) throw new RuntimeException();
        return ['id'=>$id];
    }
    public static function scheduleReconciliation($pdo,array $inspection): array { return ['status'=>'unchanged']; }
}
STUB);
    $cursor = $root.'/home/private/3dtilesnederland/reconciliation/local/cursor';
    $log = $root.'/inspected';
    $run = static function(array $ids, string $fail='') use ($root,$log): array {
        file_put_contents($log,'');
        $env = ['HOME'=>$root.'/home','MIGRATION_ENV'=>'local','FIXTURE_IDS'=>json_encode($ids),'FIXTURE_LOG'=>$log,'FAIL_ID'=>$fail];
        $p = proc_open([PHP_BINARY,$root.'/scripts/reconcile-api-keys.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);
        if (!is_resource($p)) throw new RuntimeException('Process failed.');
        fclose($pipes[0]); $out=stream_get_contents($pipes[1]); fclose($pipes[1]); $err=stream_get_contents($pipes[2]); fclose($pipes[2]);
        $exit=proc_close($p);
        return [$exit,$out,$err,array_map('intval',file($log,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES))];
    };
    $expect = static function(array $result,int $exit,string $summary,array $ids,string $value,string $label) use ($cursor): void {
        check($result[0]===$exit && str_contains($result[1],$summary) && $result[3]===$ids && is_file($cursor) && file_get_contents($cursor)===$value,$label);
    };
    $expect($run([2,5]),0,'reason=scan_complete processed=2 unchanged=2',[2,5],"0\n",'Missing cursor starts at zero');
    foreach (['text', '-1', '01', str_repeat('9',30), ''] as $i=>$bad) {
        file_put_contents($cursor,$bad); $r=$run([2,5]);
        check($r[0]===1 && str_contains($r[2],'Reconciliation failed during cursor initialization.') && $r[3]===[] && file_get_contents($cursor)===$bad,'Invalid cursor '.($i+1).' rejected unchanged');
    }
    file_put_contents($cursor,"2\n");
    $expect($run([2,5,9]),0,'reason=scan_complete processed=2 unchanged=2',[5,9],"0\n",'Resume after stored ID');
    file_put_contents($cursor,"99\n");
    $expect($run([2,5]),0,'reason=scan_complete processed=0',[],"0\n",'Cursor beyond last ID resets');
    $ids=range(1,105);
    $expect($run($ids),0,'reason=key_limit processed=100 unchanged=100',range(1,100),"100\n",'Batch limit preserves cursor');
    $expect($run($ids),0,'reason=scan_complete processed=5 unchanged=5',range(101,105),"0\n",'Next batch completes scan');
    $expect($run(range(1,100)),0,'reason=key_limit processed=100 unchanged=100',range(1,100),"100\n",'Exact batch boundary');
    $expect($run(range(1,100)),0,'reason=scan_complete processed=0',[],"0\n",'Exact boundary resets on next run');
    $expect($run([2,5,9],'5'),1,'reason=error processed=1 unchanged=1',[2,5],"2\n",'Interrupted scan preserves last successful ID');
    $expect($run([2,5,9]),0,'reason=scan_complete processed=2 unchanged=2',[5,9],"0\n",'Interrupted scan resumes');
} catch (Throwable $e) { ++$failed; echo '[ERROR] '.get_class($e).' line='.$e->getLine().PHP_EOL; }
finally { if (is_dir($root)) { removeTree($root); } check(!file_exists($root),'Isolated sandbox removed'); }
echo "\nPassed: $passed\nFailed: $failed\nResult: ".($failed===0?'OK':'FAILED').PHP_EOL;
exit($failed===0?0:1);
