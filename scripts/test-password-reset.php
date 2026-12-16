<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
putenv('MIGRATION_ENV=local');
require_once __DIR__.'/../lib/RegistrationService.php';
require_once __DIR__.'/../lib/EmailVerificationService.php';
require_once __DIR__.'/../lib/PasswordResetService.php';
require_once __DIR__.'/../lib/MailTemplates.php';
if (getenv('APP_ENV') !== 'local') throw new RuntimeException('LOCAL only.');
function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label.': FAILED');
    echo $label.': OK'.PHP_EOL;
}
$pdo=database_pdo();
try {
    $pdo->beginTransaction();
    $email='reset-'.bin2hex(random_bytes(8)).'@example.invalid';
    $r=RegistrationService::register($pdo,['email'=>$email,'password'=>'Original-password-123!','display_name'=>'Reset test']);
    $id=$r['user_id'];
    check(PasswordResetService::request($pdo,'unknown-'.bin2hex(random_bytes(8)).'@example.invalid')===null,'Unknown user ignored');
    check(PasswordResetService::request($pdo,$email)===null,'Pending user ignored');
    check(EmailVerificationService::verify($pdo,$r['verification_token']),'User verified');
    $s=$pdo->prepare("UPDATE users SET status='suspended' WHERE id=?"); $s->execute([$id]);
    check(PasswordResetService::request($pdo,$email)===null,'Suspended user ignored');
    $s=$pdo->prepare("UPDATE users SET status='active' WHERE id=?"); $s->execute([$id]);
    $first=PasswordResetService::request($pdo,$email);
    check($first!==null,'Reset issued');
    check(PasswordResetService::request($pdo,$email)===null,'Cooldown enforced');
    $s=$pdo->prepare("UPDATE auth_tokens SET created_at=TIMESTAMPADD(MINUTE,-2,UTC_TIMESTAMP()) WHERE user_id=? AND token_type='password_reset'"); $s->execute([$id]);
    $second=PasswordResetService::request($pdo,$email);
    check($second!==null,'Replacement issued');
    check(!PasswordResetService::reset($pdo,$first['reset_token'],'Replacement-password-123!'),'Old token rejected');
    $token=$second['reset_token'];
    $s=$pdo->prepare("SELECT token_hash,TIMESTAMPDIFF(SECOND,created_at,expires_at) AS lifetime FROM auth_tokens WHERE user_id=? AND token_type='password_reset' AND used_at IS NULL AND expires_at>UTC_TIMESTAMP()"); $s->execute([$id]); $rows=$s->fetchAll();
    check(count($rows)===1 && $rows[0]['token_hash']===hash('sha256',$token) && (int)$rows[0]['lifetime']===3600,'Hashed token valid for one hour');
    check(!PasswordResetService::reset($pdo,'invalid','Replacement-password-123!'),'Malformed token rejected');
    check(!PasswordResetService::reset($pdo,$r['verification_token'],'Replacement-password-123!'),'Wrong token type rejected');
    try { PasswordResetService::reset($pdo,$token,'weak'); throw new RuntimeException('Weak password accepted'); } catch (InvalidArgumentException $e) { check(true,'Weak password rejected'); }
    $s=$pdo->prepare('SELECT session_version FROM users WHERE id=?'); $s->execute([$id]); $version=(int)$s->fetchColumn();
    check(PasswordResetService::reset($pdo,$token,'Replacement-password-123!'),'Valid reset accepted');
    $s=$pdo->prepare('SELECT password_hash,session_version FROM users WHERE id=?'); $s->execute([$id]); $u=$s->fetch();
    check(password_verify('Replacement-password-123!',$u['password_hash']) && !password_verify('Original-password-123!',$u['password_hash']),'Password replaced');
    check((int)$u['session_version']===$version+1,'Session version incremented');
    check(!PasswordResetService::reset($pdo,$token,'Another-password-123!'),'Replay rejected');
    $s=$pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE user_id=? AND event_type='auth.password_reset_completed'"); $s->execute([$id]); check((int)$s->fetchColumn()===1,'Audit event');
    foreach (['nl','en'] as $lang) { $url='http://127.0.0.1:8080/api/account/reset-password.php#token='.$token; $m=MailTemplates::passwordReset($lang,$url); check(str_contains($m['text'],$url) && str_contains($m['html'],$url),'Mail template '.$lang); }
    $pdo->rollBack();
    $s=$pdo->prepare('SELECT COUNT(*) FROM users WHERE id=?'); $s->execute([$id]); check((int)$s->fetchColumn()===0,'Rollback user');
} finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
