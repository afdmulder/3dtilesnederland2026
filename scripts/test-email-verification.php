<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
putenv('MIGRATION_ENV=local');
require_once __DIR__.'/../lib/RegistrationService.php';
require_once __DIR__.'/../lib/EmailVerificationService.php';
if (getenv('APP_ENV') !== 'local') throw new RuntimeException('LOCAL only.');
$pdo=database_pdo();
function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label.': FAILED');
    echo $label.': OK'.PHP_EOL;
}
try {
    $pdo->beginTransaction();
    $r=RegistrationService::register($pdo,['email'=>'verify-'.bin2hex(random_bytes(8)).'@example.invalid','password'=>'Test-password-123!','display_name'=>'Verification test']);
    $token=$r['verification_token'];
    check(!EmailVerificationService::verify($pdo,'bad'),'Malformed token rejected');
    check(!EmailVerificationService::verify($pdo,bin2hex(random_bytes(32))),'Unknown token rejected');
    $s=$pdo->prepare('UPDATE auth_tokens SET expires_at=TIMESTAMPADD(SECOND,-1,UTC_TIMESTAMP()) WHERE user_id=?'); $s->execute([$r['user_id']]);
    check(!EmailVerificationService::verify($pdo,$token),'Expired token rejected');
    $s=$pdo->prepare('UPDATE auth_tokens SET expires_at=TIMESTAMPADD(HOUR,24,UTC_TIMESTAMP()) WHERE user_id=?'); $s->execute([$r['user_id']]);
    $s=$pdo->prepare("UPDATE users SET status='suspended' WHERE id=?"); $s->execute([$r['user_id']]);
    check(!EmailVerificationService::verify($pdo,$token),'Suspended user rejected');
    $s=$pdo->prepare("UPDATE users SET status='pending' WHERE id=?"); $s->execute([$r['user_id']]);
    check(EmailVerificationService::verify($pdo,$token),'Valid token accepted');
    $s=$pdo->prepare('SELECT status,email_verified_at FROM users WHERE id=?'); $s->execute([$r['user_id']]); $u=$s->fetch();
    check($u['status']==='active' && $u['email_verified_at']!==null,'User activated');
    $s=$pdo->prepare('SELECT used_at FROM auth_tokens WHERE user_id=?'); $s->execute([$r['user_id']]); check($s->fetchColumn()!==null,'Token consumed');
    check(!EmailVerificationService::verify($pdo,$token),'Replay rejected');
    $s=$pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE user_id=? AND event_type='user.email_verified'"); $s->execute([$r['user_id']]); check((int)$s->fetchColumn()===1,'Audit event');
    $pdo->rollBack();
    $s=$pdo->prepare('SELECT COUNT(*) FROM users WHERE id=?'); $s->execute([$r['user_id']]); check((int)$s->fetchColumn()===0,'Rollback user');
} finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
