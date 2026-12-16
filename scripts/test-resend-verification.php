<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
putenv('MIGRATION_ENV=local');
require_once __DIR__.'/../lib/RegistrationService.php';
require_once __DIR__.'/../lib/ResendVerificationService.php';
require_once __DIR__.'/../lib/EmailVerificationService.php';
if (getenv('APP_ENV') !== 'local') throw new RuntimeException('LOCAL only.');
$pdo=database_pdo();
function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label.': FAILED');
    echo $label.': OK'.PHP_EOL;
}
try {
    $pdo->beginTransaction();
    $email='resend-'.bin2hex(random_bytes(8)).'@example.invalid';
    $r=RegistrationService::register($pdo,['email'=>$email,'password'=>'Test-password-123!','display_name'=>'Resend test']);
    $id=$r['user_id'];
    check(ResendVerificationService::resend($pdo,'unknown-'.bin2hex(random_bytes(8)).'@example.invalid')===null,'Unknown user ignored');
    check(ResendVerificationService::resend($pdo,$email)===null,'Cooldown enforced');
    $s=$pdo->prepare('UPDATE auth_tokens SET created_at=TIMESTAMPADD(MINUTE,-2,UTC_TIMESTAMP()) WHERE user_id=?'); $s->execute([$id]);
    $s=$pdo->prepare("UPDATE users SET status='suspended' WHERE id=?"); $s->execute([$id]);
    check(ResendVerificationService::resend($pdo,$email)===null,'Suspended user ignored');
    $s=$pdo->prepare("UPDATE users SET status='pending' WHERE id=?"); $s->execute([$id]);
    $new=ResendVerificationService::resend($pdo,$email);
    check($new!==null && $new['verification_token']!==$r['verification_token'],'Replacement issued');
    check(!EmailVerificationService::verify($pdo,$r['verification_token']),'Old token rejected');
    $s=$pdo->prepare("SELECT token_hash,TIMESTAMPDIFF(SECOND,created_at,expires_at) AS lifetime FROM auth_tokens WHERE user_id=? AND expires_at>UTC_TIMESTAMP() AND used_at IS NULL"); $s->execute([$id]); $rows=$s->fetchAll();
    check(count($rows)===1 && $rows[0]['token_hash']===hash('sha256',$new['verification_token']) && (int)$rows[0]['lifetime']===86400,'Single hashed replacement valid for 24 hours');
    $s=$pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE user_id=? AND event_type='user.verification_resent'"); $s->execute([$id]); check((int)$s->fetchColumn()===1,'Audit event');
    check(EmailVerificationService::verify($pdo,$new['verification_token']),'Replacement accepted');
    check(ResendVerificationService::resend($pdo,$email)===null,'Active user ignored');
    $pdo->rollBack();
    $s=$pdo->prepare('SELECT COUNT(*) FROM users WHERE id=?'); $s->execute([$id]); check((int)$s->fetchColumn()===0,'Rollback user');
} finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
