<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/MailRouting.php';

$passed = 0;
$failed = 0;
function check(bool $ok): void {
    if (!$ok) throw new RuntimeException('Assertion failed.');
}
function run(string $name, callable $test): void {
    global $passed, $failed;
    try {
        $test();
        $passed++;
        echo "PASS | $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL | $name: " . get_class($e) . "\n";
    }
}
function blocked(callable $fn): void {
    try { $fn(); } catch (InvalidArgumentException|RuntimeException $e) { return; }
    throw new LogicException('Expected routing rejection.');
}
function route(string|false $env, string|false $redirect, string $to = 'linda@example.com', string $subject = 'Verify'): array {
    return MailRouting::resolve($env, $redirect, $to, $subject, '<p>body</p>', 'body');
}
foreach (['local','test'] as $env) {
    run(strtoupper($env) . ' routes only to configured mailbox', function () use ($env) {
        $r = route($env, 'test@example.net');
        check($r['to'] === 'test@example.net');
        check($r['subject'] === '[' . strtoupper($env) . '] Verify');
        check(str_contains($r['html'], 'linda@example.com') && str_contains($r['html'], '<p>body</p>'));
        check(str_contains($r['text'], 'linda@example.com') && str_ends_with($r['text'], 'body'));
    });
    foreach ([false, '', 'not-an-email', 'one@example.com,two@example.com', "one@example.com\r\nBcc: other@example.com"] as $i => $redirect) {
        run(strtoupper($env) . ' blocks invalid redirect #' . ($i+1), fn() => blocked(fn() => route($env, $redirect)));
    }
}
run('PROD direct, untouched', fn() => check(route('prod', false) === [
    'to'=>'linda@example.com','subject'=>'Verify','html'=>'<p>body</p>','text'=>'body'
]));
run('PROD ignores a configured redirect', fn() => check(route('prod','test@example.net') === route('prod',false)));
run('PROD ignores invalid redirect', fn() => check(route('prod','invalid') === route('prod',false)));
run('Missing environment blocked', fn() => blocked(fn() => route(false,'test@example.net')));
run('Unknown environment blocked', fn() => blocked(fn() => route('staging','test@example.net')));
run('Invalid original recipient blocked', fn() => blocked(fn() => route('local','test@example.net','not-an-email')));
run('Multiple original recipients blocked', fn() => blocked(fn() => route('local','test@example.net','one@example.com,two@example.com')));
run('Subject injection blocked', fn() => blocked(fn() => route('local','test@example.net','linda@example.com',"Verify\r\nBcc: bad@example.com")));
echo "$passed/" . ($passed + $failed) . " TESTS PASSED\n";
exit($failed === 0 ? 0 : 1);
