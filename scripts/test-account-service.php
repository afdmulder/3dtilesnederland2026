<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
putenv('MIGRATION_ENV=local');
require_once __DIR__ . '/../lib/AccountService.php';
function check(bool $condition, string $label): void {
    if (!$condition) { throw new RuntimeException('FAILED: ' . $label); }
    echo $label . ': OK' . PHP_EOL;
}
$uuids = [];
for ($i = 0; $i < 1000; $i++) {
    $uuid = Uuid::v4();
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $uuid)) { throw new RuntimeException('Invalid UUID'); }
    $uuids[] = $uuid;
}
check(count(array_unique($uuids)) === 1000, 'UUID format and uniqueness');
$pdo = database_pdo();
if (getenv('APP_ENV') !== 'local' || $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'u310942610_3dtiles_local') { throw new RuntimeException('LOCAL database required'); }
try {
    AccountService::createPersonalAccount($pdo, 1, 'Test');
    throw new RuntimeException('Missing transaction accepted');
} catch (LogicException $e) { check(true, 'Transaction required'); }
$userUuid = Uuid::v4();
$accountUuid = null;
try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("INSERT INTO users (uuid,email,status) VALUES (?, ?, 'pending')");
    $stmt->execute([$userUuid, $userUuid . '@example.invalid']);
    $userId = (int) $pdo->lastInsertId();
    $account = AccountService::createPersonalAccount($pdo, $userId, 'Account service test');
    $accountUuid = $account['uuid'];
    $stmt = $pdo->prepare('SELECT a.account_type, a.status, m.role, s.status AS subscription_status, p.code FROM accounts a JOIN account_members m ON m.account_id=a.id JOIN account_subscriptions s ON s.account_id=a.id JOIN subscription_plans p ON p.id=s.subscription_plan_id WHERE a.id=? AND m.user_id=?');
    $stmt->execute([$account['id'], $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    check($row === ['account_type'=>'personal','status'=>'active','role'=>'owner','subscription_status'=>'free','code'=>'FREE'], 'Personal account, owner and FREE subscription');
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE entity_uuid=? AND event_type='account.created' AND user_id=?");
    $stmt->execute([$accountUuid, $userId]);
    check((int)$stmt->fetchColumn() === 1, 'Audit event');
    try {
        AccountService::createPersonalAccount($pdo, $userId, 'Duplicate');
        throw new RuntimeException('Duplicate accepted');
    } catch (DomainException $e) { check(true, 'Duplicate personal account rejected'); }
} finally {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
}
foreach (['users'=>$userUuid,'accounts'=>$accountUuid] as $table=>$uuid) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE uuid=?");
    $stmt->execute([$uuid]);
    check((int)$stmt->fetchColumn() === 0, 'Rollback ' . $table);
}
$stmt = $pdo->prepare('SELECT COUNT(*) FROM audit_log WHERE entity_uuid=?');
$stmt->execute([$accountUuid]);
check((int)$stmt->fetchColumn() === 0, 'Rollback audit');
foreach (['account_members','account_subscriptions'] as $table) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE account_id=?");
    $stmt->execute([$account['id']]);
    check((int)$stmt->fetchColumn() === 0, 'Rollback ' . $table);
}
