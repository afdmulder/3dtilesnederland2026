<?php
declare(strict_types=1);
require_once __DIR__.'/AccountService.php';
final class GoogleAuthenticationService
{
    // Accept only identities validated by GoogleOAuthService.
    public static function authenticate(PDO $pdo, array $identity, ?array $linkUser=null): array
    {
        if (!$pdo->inTransaction()) throw new LogicException('Transaction required.');
        $s=$pdo->prepare("SELECT user_id FROM user_identities WHERE provider='google' AND provider_user_id=?");
        $s->execute([$identity['sub']]); $owner=$s->fetchColumn();
        if ($linkUser!==null || $owner!==false) {
            $id=$linkUser['id']??$owner;
            $s=$pdo->prepare('SELECT * FROM users WHERE id=? FOR UPDATE');
            $s->execute([$id]); $u=$s->fetch();
            if (!$u || $u['status']!=='active' || $u['email_verified_at']===null) throw new DomainException('Account unavailable.');
            if ($linkUser!==null) {
                if ((string)$u['session_version']!==(string)$linkUser['session_version'] || $u['email']!==$identity['email'] || ($owner!==false && (int)$owner!==(int)$id)) throw new DomainException('Link unavailable.');
                $s=$pdo->prepare("SELECT provider_user_id FROM user_identities WHERE user_id=? AND provider='google' FOR UPDATE");
                $s->execute([$id]); $existing=$s->fetchAll(PDO::FETCH_COLUMN);
                if ($existing && $existing!==[$identity['sub']]) throw new DomainException('Link unavailable.');
                if (!$existing) {
                    $s=$pdo->prepare("INSERT INTO user_identities(user_id,provider,provider_user_id,email) VALUES (?,'google',?,?)");
                    $s->execute([$id,$identity['sub'],$identity['email']]);
                    AuditLog::write(eventType:'auth.google_linked',userId:(int)$id,pdo:$pdo);
                }
            }
        } else {
            $s=$pdo->prepare('SELECT id FROM users WHERE email=? FOR UPDATE');
            $s->execute([$identity['email']]);
            if ($s->fetchColumn()!==false) throw new DomainException('Explicit account linking required.');
            $uuid=Uuid::v4();
            $s=$pdo->prepare("INSERT INTO users(uuid,email,display_name,status,email_verified_at) VALUES (?,?,?,'active',UTC_TIMESTAMP())");
            $s->execute([$uuid,$identity['email'],$identity['name']]); $id=(int)$pdo->lastInsertId();
            $s=$pdo->prepare("INSERT INTO user_identities(user_id,provider,provider_user_id,email) VALUES (?,'google',?,?)");
            $s->execute([$id,$identity['sub'],$identity['email']]);
            AccountService::createPersonalAccount($pdo,$id,$identity['name']);
            AuditLog::write(eventType:'user.registered',userId:$id,entityType:'user',entityUuid:$uuid,metadata:['provider'=>'google'],pdo:$pdo);
            $s=$pdo->prepare('SELECT * FROM users WHERE id=?'); $s->execute([$id]); $u=$s->fetch();
        }
        if ($linkUser===null) {
            $s=$pdo->prepare('UPDATE users SET login_count=login_count+1,last_login_at=UTC_TIMESTAMP() WHERE id=?'); $s->execute([$u['id']]);
            AuditLog::write(eventType:'auth.login_success',userId:(int)$u['id'],metadata:['provider'=>'google'],pdo:$pdo);
        }
        unset($u['password_hash']);
        return $u;
    }
}
