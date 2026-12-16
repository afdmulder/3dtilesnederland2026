<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
putenv('MIGRATION_ENV=local');
require_once __DIR__.'/../lib/RegistrationService.php';
require_once __DIR__.'/../lib/EmailVerificationService.php';
require_once __DIR__.'/../lib/LoginService.php';
if (getenv('APP_ENV')!=='local') throw new RuntimeException('LOCAL only.');
function check(bool $ok,string $label): void { if (!$ok) throw new RuntimeException($label.': FAILED'); echo $label.': OK'.PHP_EOL; }
$pdo=database_pdo();
try {
    $pdo->beginTransaction();
    $email='login-'.bin2hex(random_bytes(8)).'@example.invalid'; $password='Test-password-123!';
    $r=RegistrationService::register($pdo,['email'=>$email,'password'=>$password,'display_name'=>'Login test']);
    check(LoginService::login($pdo,'unknown@example.invalid',$password)===null,'Unknown user rejected');
    check(LoginService::login($pdo,$email,$password)===null,'Pending user rejected');
    check(EmailVerificationService::verify($pdo,$r['verification_token']),'Email verified');
    check(LoginService::login($pdo,$email,'wrong')===null,'Wrong password rejected');
    $s=$pdo->prepare("UPDATE users SET status=? WHERE id=?"); $s->execute(['suspended',$r['user_id']]);
    check(LoginService::login($pdo,$email,$password)===null,'Suspended user rejected');
    $s->execute(['active',$r['user_id']]);
    $s=$pdo->prepare('UPDATE users SET password_hash=? WHERE id=?'); $s->execute([password_hash($password,PASSWORD_BCRYPT,['cost'=>4]),$r['user_id']]);
    $u=LoginService::login($pdo,$email,$password);
    check($u!==null && (int)$u['id']===$r['user_id'] && !isset($u['password_hash']),'Valid login');
    $s=$pdo->prepare('SELECT login_count,last_login_at,password_hash,session_version FROM users WHERE id=?'); $s->execute([$r['user_id']]); $row=$s->fetch();
    check((int)$row['login_count']===1 && $row['last_login_at']!==null,'Login statistics');
    check(!password_needs_rehash($row['password_hash'],PASSWORD_BCRYPT),'Password rehashed');
    check((int)$row['session_version']===1,'Session version initialized');
    $s=$pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE user_id=? AND event_type='auth.login_success'"); $s->execute([$r['user_id']]); check((int)$s->fetchColumn()===1,'Audit event');
    $pdo->rollBack();
    $s=$pdo->prepare('SELECT COUNT(*) FROM users WHERE id=?'); $s->execute([$r['user_id']]); check((int)$s->fetchColumn()===0,'Rollback user');
} finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
