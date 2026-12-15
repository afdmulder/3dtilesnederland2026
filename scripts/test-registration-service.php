<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
putenv('MIGRATION_ENV=local');
require_once __DIR__ . '/../lib/RegistrationService.php';
if (getenv('APP_ENV') !== 'local') { throw new RuntimeException('LOCAL only.'); }
$pdo = database_pdo();
function check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException($label . ': FAILED'); }
    echo $label . ': OK' . PHP_EOL;
}
$email = 'registration-' . bin2hex(random_bytes(8)) . '@example.invalid';
$input = ['email'=>$email,'display_name'=>'Registration test','password'=>'Test-password-123!'];
try {
    $pdo->beginTransaction();
    try { RegistrationService::register($pdo, array_replace($input,['password'=>'short'])); throw new RuntimeException('Weak password accepted'); }
    catch (InvalidArgumentException $e) { check(true,'Weak password rejected'); }
    $r = RegistrationService::register($pdo,$input);
    $s = $pdo->prepare('SELECT status,password_hash,email_verified_at FROM users WHERE id=?');
    $s->execute([$r['user_id']]); $u=$s->fetch();
    check($u['status']==='pending' && $u['email_verified_at']===null,'Pending user');
    check(password_verify($input['password'],$u['password_hash']),'Password hash');
    $s=$pdo->prepare("SELECT COUNT(*) FROM user_identities WHERE user_id=? AND provider='local' AND provider_user_id=?");
    $s->execute([$r['user_id'],$r['user_uuid']]); check((int)$s->fetchColumn()===1,'Local identity');
    $s=$pdo->prepare("SELECT token_hash FROM auth_tokens WHERE user_id=? AND token_type='email_verification' AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()");
    $s->execute([$r['user_id']]); check($s->fetchColumn()===hash('sha256',$r['verification_token']),'Hashed verification token');
    check($r['account']['plan']==='FREE' && $r['account']['role']==='owner','Account provisioning');
    try { RegistrationService::register($pdo,$input); throw new RuntimeException('Duplicate accepted'); }
    catch (DomainException $e) { check(true,'Duplicate rejected'); }
    $pdo->rollBack();
    foreach (['users'=>'id','user_identities'=>'user_id','auth_tokens'=>'user_id','audit_log'=>'user_id','account_members'=>'user_id'] as $table=>$column) {
        $s=$pdo->prepare("SELECT COUNT(*) FROM $table WHERE $column=?"); $s->execute([$r['user_id']]); check((int)$s->fetchColumn()===0,'Rollback '.$table);
    }
    foreach (['accounts'=>'id','account_subscriptions'=>'account_id'] as $table=>$column) {
        $s=$pdo->prepare("SELECT COUNT(*) FROM $table WHERE $column=?"); $s->execute([$r['account']['id']]); check((int)$s->fetchColumn()===0,'Rollback '.$table);
    }
} finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
