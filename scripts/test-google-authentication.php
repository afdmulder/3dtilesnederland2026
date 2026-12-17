<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);

require_once __DIR__.'/../lib/GoogleOAuthService.php';

//--------------------------------------------------
// Test helpers
//--------------------------------------------------

function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label.': FAILED');
    }

    echo $label.': OK'.PHP_EOL;
}

function rejected(callable $fn, string $label): void
{
    try {
        $fn();
    } catch (DomainException $e) {

        check(true, $label);

        return;
    }

    throw new RuntimeException($label.': FAILED');
}

//--------------------------------------------------
// Initialize OAuth test configuration
//--------------------------------------------------

$_SESSION = [];

$config = [
    'id'       => 'test-client',
    'redirect' => 'http://127.0.0.1:8080/api/account/google-callback.php'
];

//--------------------------------------------------
// PKCE and single-use authorization transaction
//--------------------------------------------------

$url = GoogleOAuthService::begin(
    $config,
    ['mode' => 'login']
);

parse_str(
    parse_url($url, PHP_URL_QUERY),
    $query
);

$tx = GoogleOAuthService::consume($query['state']);

check(
    $query['code_challenge'] === rtrim(
        strtr(
            base64_encode(
                hash('sha256', $tx['verifier'], true)
            ),
            '+/',
            '-_'
        ),
        '='
    ),
    'PKCE S256'
);

rejected(
    fn() => GoogleOAuthService::consume($query['state']),
    'State replay rejected'
);

//--------------------------------------------------
// Invalid state must preserve authorization transaction
//--------------------------------------------------

GoogleOAuthService::begin($config, ['mode' => 'login']);

$originalTx = $_SESSION['google_oauth'];

rejected(
    fn() => GoogleOAuthService::consume('wrong'),
    'Wrong state rejected'
);

check(
    ($_SESSION['google_oauth'] ?? null) === $originalTx,
    'Wrong state preserves transaction'
);

//--------------------------------------------------
// Missing state must preserve authorization transaction
//--------------------------------------------------

rejected(
    fn() => GoogleOAuthService::consume(null),
    'Missing state rejected'
);

check(
    ($_SESSION['google_oauth'] ?? null) === $originalTx,
    'Missing state preserves transaction'
);

//--------------------------------------------------
// Valid state remains usable
//--------------------------------------------------

check(
    GoogleOAuthService::consume($originalTx['state']) === $originalTx,
    'Valid state accepted after invalid attempts'
);

check(
    !isset($_SESSION['google_oauth']),
    'Valid state consumes transaction'
);

//--------------------------------------------------
// Expired authorization transaction
//--------------------------------------------------

GoogleOAuthService::begin($config, ['mode' => 'login']);

$expiredState = $_SESSION['google_oauth']['state'];

$_SESSION['google_oauth']['expires'] = time() - 1;

rejected(
    fn() => GoogleOAuthService::consume($expiredState),
    'Expired transaction rejected'
);

check(
    !isset($_SESSION['google_oauth']),
    'Expired transaction removed'
);

//--------------------------------------------------
// Valid Google identity fixture
//--------------------------------------------------

$claims = [
    'iss'            => 'https://accounts.google.com',
    'aud'            => 'test-client',
    'exp'            => time() + 60,
    'nonce'          => $tx['nonce'],
    'email_verified' => true,
    'sub'            => '123456789',
    'email'          => 'test@gmail.com',
    'name'           => 'Test'
];

check(
    GoogleOAuthService::claims(
        $claims,
        'test-client',
        $tx['nonce']
    )['sub'] === '123456789',
    'Valid claims'
);

//--------------------------------------------------
// Invalid identity claims
//--------------------------------------------------

foreach (
    [
        'iss'            => 'wrong',
        'aud'            => 'wrong',
        'exp'            => 0,
        'nonce'          => 'wrong',
        'email_verified' => false,
        'sub'            => 'wrong'
    ] as $key => $value
) {

    rejected(
        fn() => GoogleOAuthService::claims(
            array_replace($claims, [$key => $value]),
            'test-client',
            $tx['nonce']
        ),
        "Invalid $key rejected"
    );
}

//--------------------------------------------------
// Google-authoritative email addresses
//--------------------------------------------------

check(
    GoogleOAuthService::claims(
        $claims,
        'test-client',
        $tx['nonce']
    )['email'] === 'test@gmail.com',
    'Verified Gmail address accepted'
);

$workspaceClaims = array_replace(
    $claims,
    [
        'email' => 'test@example.invalid',
        'hd'    => 'example.invalid'
    ]
);

check(
    GoogleOAuthService::claims(
        $workspaceClaims,
        'test-client',
        $tx['nonce']
    )['email'] === 'test@example.invalid',
    'Verified Google Workspace address accepted'
);

//--------------------------------------------------
// External email addresses without Google authority
//--------------------------------------------------

$externalClaims = array_replace(
    $claims,
    ['email' => 'test@example.invalid']
);

rejected(
    fn() => GoogleOAuthService::claims(
        $externalClaims,
        'test-client',
        $tx['nonce']
    ),
    'External email without hd rejected'
);

rejected(
    fn() => GoogleOAuthService::claims(
        array_replace($externalClaims, ['hd' => '']),
        'test-client',
        $tx['nonce']
    ),
    'External email with empty hd rejected'
);

//--------------------------------------------------
// Workspace email must also be verified
//--------------------------------------------------

rejected(
    fn() => GoogleOAuthService::claims(
        array_replace(
            $workspaceClaims,
            ['email_verified' => false]
        ),
        'test-client',
        $tx['nonce']
    ),
    'Unverified Workspace email rejected'
);

//--------------------------------------------------
// Stop before database tests in offline mode
//--------------------------------------------------

if (in_array('--offline', $argv, true)) exit(0);
putenv('MIGRATION_ENV=local');
require_once __DIR__.'/../lib/GoogleAuthenticationService.php';
if (getenv('APP_ENV')!=='local') throw new RuntimeException('LOCAL only');
$pdo=database_pdo();
try {
    $pdo->beginTransaction();
    $identity=['sub'=>(string)random_int(100000000000000,999999999999999),'email'=>'google-'.bin2hex(random_bytes(8)).'@example.invalid','name'=>'Google test'];
    $u=GoogleAuthenticationService::authenticate($pdo,$identity);
    check($u['status']==='active','New user active');
    check(GoogleAuthenticationService::authenticate($pdo,$identity)['id']===$u['id'],'Returning identity');
    rejected(fn()=>GoogleAuthenticationService::authenticate($pdo,array_replace($identity,['sub'=>$identity['sub'].'1'])),'Email collision rejected');
    $s=$pdo->prepare("UPDATE users SET status='suspended' WHERE id=?"); $s->execute([$u['id']]);
    rejected(fn()=>GoogleAuthenticationService::authenticate($pdo,$identity),'Suspended user rejected');
    //--------------------------------------------------
    // Explicit account linking using isolated fixtures
    //--------------------------------------------------
    require_once __DIR__.'/../lib/LoginService.php';
    $email='link-'.bin2hex(random_bytes(12)).'@example.invalid';
    $password=bin2hex(random_bytes(20));
    $uuid=Uuid::v4();
    $s=$pdo->prepare("INSERT INTO users(uuid,email,display_name,password_hash,status,email_verified_at) VALUES (?,?,?,?,'active',UTC_TIMESTAMP())");
    $s->execute([$uuid,$email,'Link test',password_hash($password,PASSWORD_BCRYPT)]);
    $id=(int)$pdo->lastInsertId();
    $s=$pdo->prepare("INSERT INTO user_identities(user_id,provider,provider_user_id,email) VALUES (?,'local',?,?)");
    $s->execute([$id,$uuid,$email]);
    AccountService::createPersonalAccount($pdo,$id,'Link test');
    $local=LoginService::login($pdo,$email,$password);
    check($local!==null && (int)$local['id']===$id,'Local fixture login');
    $google=['sub'=>$identity['sub'].'42','email'=>$email,'name'=>'Link test'];
    rejected(fn()=>GoogleAuthenticationService::authenticate($pdo,$google),'Local email collision rejected');
    rejected(fn()=>GoogleAuthenticationService::authenticate($pdo,$google,array_replace($local,['session_version'=>'0'])),'Stale session version rejected');
    rejected(fn()=>GoogleAuthenticationService::authenticate($pdo,array_replace($google,['email'=>'different@example.invalid']),$local),'Different email rejected');
    rejected(fn()=>GoogleAuthenticationService::authenticate($pdo,array_replace($google,['sub'=>$identity['sub']]),$local),'Identity owned by another user rejected');
    check((int)GoogleAuthenticationService::authenticate($pdo,$google,$local)['id']===$id,'Explicit service link succeeds');
    check((int)GoogleAuthenticationService::authenticate($pdo,$google,$local)['id']===$id,'Repeated link succeeds without error');
    $s=$pdo->prepare("SELECT COUNT(*) FROM user_identities WHERE user_id=? AND provider='google'");
    $s->execute([$id]); check((int)$s->fetchColumn()===1,'Exactly one Google identity');
    rejected(fn()=>GoogleAuthenticationService::authenticate($pdo,array_replace($google,['sub'=>$google['sub'].'1']),$local),'Second Google identity rejected');
    check((int)GoogleAuthenticationService::authenticate($pdo,$google)['id']===$id,'Linked Google login succeeds');
    check((int)(LoginService::login($pdo,$email,$password)['id']??0)===$id,'Original password login succeeds');
    check(LoginService::login($pdo,$email,'wrong-'.$password)===null,'Wrong local password rejected');
    $s=$pdo->prepare('SELECT COUNT(*) FROM account_members WHERE user_id=?');
    $s->execute([$id]); check((int)$s->fetchColumn()===1,'Exactly one account membership');
    $s=$pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE user_id=? AND event_type='auth.google_linked'");
    $s->execute([$id]); check((int)$s->fetchColumn()===1,'Exactly one link audit event');
} finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
