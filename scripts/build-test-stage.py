#!/usr/bin/env python3
"""Build a local-only, IP-restricted TEST staging directory. Never upload."""
import argparse
import json
import ipaddress
import re
from pathlib import Path
import shutil
import subprocess
import tempfile

HOST = 'test.3dtilesnederland.nl'
PRIVATE = '/home/u310942610/private/3dtilesnederland.nl/test'
ENDPOINTS = ('csrf', 'register', 'verify-email', 'resend-verification',
             'login', 'logout', 'me', 'forgot-password', 'reset-password',
             'google-login', 'google-callback')
BILLING_ENDPOINTS = ('account',)
KEY_ENDPOINTS = ('list', 'detail', 'create', 'update', 'deactivate', 'reactivate', 'revoke',
                 'origins/list', 'origins/add', 'origins/remove',
                 'datasets/list', 'datasets/add', 'datasets/remove')
CALLBACK_ENDPOINT = 'notification'
CALLBACK_PATH = '/api/billing/notification.php'
STATIC_SUFFIXES = {'.html', '.css', '.js', '.mjs', '.webp', '.png', '.jpg', '.jpeg', '.json'}
HTACCESS_TEMPLATE = r'''# 3DTilesNederland TEST only; do not install on the main domain.
<FilesMatch "\.(php4|php5|php3|php2|php|phtml)$">
    SetHandler application/x-lsphp83
</FilesMatch>
Options -Indexes
DirectoryIndex index.html
RewriteEngine On
RewriteCond %{HTTP_HOST} !^test\.3dtilesnederland\.nl$ [NC]
RewriteRule ^ - [F,L]
__IP_ACCESS__
<FilesMatch "^\.">
    Require all denied
</FilesMatch>
Header always set Cache-Control "no-store"
Header always set X-Robots-Tag "noindex, nofollow"
Header always set X-Content-Type-Options "nosniff"
Header always set Referrer-Policy "no-referrer"
<FilesMatch "\.html$">
    Header always set Content-Security-Policy "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' https:; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"
</FilesMatch>
AddType text/javascript .mjs
'''


def normalize_ips(values):
    if not values:
        raise ValueError('Specify at least one --allow-ip (public IPv4/IPv6 address).')
    addresses = []
    for value in values:
        if '%' in value:
            raise ValueError('IPv6 scope identifiers are not allowed.')
        ip = ipaddress.ip_address(value)
        if not ip.is_global or ip.is_multicast or getattr(ip, 'ipv4_mapped', None):
            raise ValueError('Only individual public unicast IP addresses are allowed.')
        if str(ip) not in addresses:
            addresses.append(str(ip))
    return tuple(addresses)


def htaccess(allowed_ips):
    ips = normalize_ips(allowed_ips)
    # Match the server-provided REMOTE_ADDR, never an HTTP forwarding header.
    # Require ip also performs an address-aware check. Noncanonical IPv6
    # representation may fail the rewrite check; it must never grant access.
    rules = []
    for ip in ips:
        patterns = [re.escape(ip)]
        parsed = ipaddress.ip_address(ip)
        if parsed.version == 6 and parsed.exploded != ip:
            patterns.append(re.escape(parsed.exploded))
        pattern = '^(' + '|'.join(patterns) + ')$'
        rules.append('RewriteCond %{REMOTE_ADDR} !' + pattern + ' [NC]')
    # The only non-IP route is exactly the signed callback POST. The Files
    # authorization override complements the rewrite guard; the dedicated
    # PHP wrapper independently enforces the full path, method and host.
    rules.extend([
        r'RewriteCond %{REQUEST_URI} !^/api/billing/notification\.php$ [OR]',
        'RewriteCond %{REQUEST_METHOD} !^POST$ [OR]',
        'RewriteCond %{QUERY_STRING} !^$',
        'RewriteRule ^ - [F,L]',
        'Require ip ' + ' '.join(ips),
        '<Files "notification.php">',
        '    Require all granted',
        '</Files>',
    ])
    return HTACCESS_TEMPLATE.replace('__IP_ACCESS__', '\n'.join(rules))


def wrapper(endpoint, allowed_ips, group='account'):
    if not ((group == 'account' and endpoint in ENDPOINTS) or
            (group == 'billing' and endpoint in BILLING_ENDPOINTS) or
            (group == 'keys' and endpoint in KEY_ENDPOINTS)):
        raise ValueError('Not an allowed endpoint')
    ips = normalize_ips(allowed_ips)
    php_ips = ', '.join(repr(ip) for ip in ips)
    exact_path = (f"\n    || explode('?', (string)($_SERVER['REQUEST_URI'] ?? ''), 2)[0] !== '/api/keys/{endpoint}.php'"
                  if group == 'keys' else '')
    dedicated_marker = "\ndefine('TILES_TEST_KEY_ENTRYPOINT', true);" if group == 'keys' else ''
    return f'''<?php
declare(strict_types=1);
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
header('Cache-Control: no-store');
$remote = @inet_pton((string)($_SERVER['REMOTE_ADDR'] ?? ''));
$allowed = array_map('inet_pton', [{php_ips}]);
if (strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) !== '{HOST}'
    || !in_array(PHP_SAPI, ['litespeed','fpm-fcgi','cgi-fcgi','apache2handler'], true)
    || $remote === false || !in_array($remote, $allowed, true){exact_path}) {{
    http_response_code(403);
    exit;
}}
if (!putenv('DEPLOYMENT_ENV=test')) {{ http_response_code(503); exit; }}
define('TILES_TEST_ENTRYPOINT', true);{dedicated_marker}
require '{PRIVATE}/app/api/{group}/{endpoint}.php';
'''


def callback_wrapper():
    return f'''<?php
declare(strict_types=1);
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
header('Cache-Control: no-store');
if (strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) !== '{HOST}'
    || !in_array(PHP_SAPI, ['litespeed','fpm-fcgi','cgi-fcgi','apache2handler'], true)
    || ($_SERVER['REQUEST_URI'] ?? '') !== '{CALLBACK_PATH}'
    || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {{
    http_response_code(403);
    exit;
}}
if (!putenv('DEPLOYMENT_ENV=test')) {{ http_response_code(503); exit; }}
define('TILES_TEST_BILLING_CALLBACK_ENTRYPOINT', true);
require '{PRIVATE}/app/api/billing/{CALLBACK_ENDPOINT}.php';
'''


def checked_files(root, dirs_suffixes):
    names = []
    for directory, suffixes in dirs_suffixes.items():
        start = root / directory
        if not start.is_dir() or start.is_symlink():
            raise ValueError(f'Missing or unsafe directory: {directory}')
        for path in sorted(start.rglob('*')):
            if path.is_symlink():
                raise ValueError(f'Symlink rejected: {path.relative_to(root)}')
            if path.is_dir():
                continue
            rel = path.relative_to(root)
            if path.name == ".DS_Store":
                continue
            if any(part.startswith('.') for part in rel.parts):
                raise ValueError(f'Hidden file rejected: {rel}')
            if not path.is_file() or path.suffix not in suffixes:
                raise ValueError(f'Unexpected file: {rel}')
            names.append(rel)
    return names


def private_files(root):
    # Only the application source. No .env, vendor, tests or deployment credentials.
    names = checked_files(root, {'api': {'.php'}, 'config': {'.php'}, 'lib': {'.php'},
                                 'database/migrations': {'.sql'}, 'database/seeds': {'.sql'}})
    for name in ('composer.json', 'composer.lock', 'scripts/migrate.php', 'scripts/seed.php', 'scripts/lib/sql-parser.php', 'scripts/check-test-billing-connection.php', 'scripts/process-test-billing-notifications.php', 'scripts/sync-api-keys.php', 'scripts/sync-test-api-keys.php'):
        path = root / name
        if not path.is_file() or path.is_symlink():
            raise ValueError(f'Missing or unsafe file: {name}')
        names.append(Path(name))
    return names


def static_files(root):
    names = checked_files(root, {'.': STATIC_SUFFIXES})
    if Path('index.html') not in names or Path('account/index.html') not in names:
        raise ValueError('Incomplete frontend build')
    if any(n.parts[0] == 'api' or n.parts[0] in ('config','lib','vendor','database','scripts') for n in names):
        raise ValueError('Unexpected public path')
    return names


def copy(root, target, names):
    for name in names:
        dest = target / name
        dest.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(root / name, dest)


def stage(root, output, allowed_ips):
    private = private_files(root)
    dist = root / 'frontend/dist'
    static = static_files(dist)
    with tempfile.TemporaryDirectory(prefix='.tiles-stage-', dir=output.parent) as temp:
        parent = Path(temp) / 'release'
        pub, app = parent / 'public', parent / 'private/app'
        copy(root, app, private)
        copy(dist, pub, static)
        (pub / '.htaccess').write_text(htaccess(allowed_ips))
        (pub / 'robots.txt').write_text('User-agent: *\nDisallow: /\n')
        (pub / 'api/account').mkdir(parents=True, exist_ok=True)
        for endpoint in ENDPOINTS:
            (pub / 'api/account' / (endpoint + '.php')).write_text(wrapper(endpoint, allowed_ips))
        (pub / 'api/billing').mkdir(parents=True, exist_ok=True)
        for endpoint in BILLING_ENDPOINTS:
            (pub / 'api/billing' / (endpoint + '.php')).write_text(wrapper(endpoint, allowed_ips, 'billing'))
        (pub / 'api/billing' / (CALLBACK_ENDPOINT + '.php')).write_text(callback_wrapper())
        for endpoint in KEY_ENDPOINTS:
            target = pub / 'api/keys' / (endpoint + '.php')
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_text(wrapper(endpoint, allowed_ips, 'keys'))
        (parent / 'manifest.json').write_text(json.dumps({
            'stage': 'test-accounts-4-key-management', 'host': HOST, 'private_target': PRIVATE + '/app',
            'access_policy': 'explicit-ip-allowlist-with-signed-callback',
            'callback_policy': 'exact-POST-HMAC', 'allowed_ip_count': len(allowed_ips),
            'public_target': '/home/u310942610/domains/3dtilesnederland.nl/public_html/test',
            'git_commit': subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=root, text=True).strip(),
            'private_files': len(private), 'static_files': len(static), 'account_routes': list(ENDPOINTS), 'billing_routes': list(BILLING_ENDPOINTS) + [CALLBACK_ENDPOINT], 'key_routes': list(KEY_ENDPOINTS)
        }, indent=2)+'\n')
        if output.exists() or output.is_symlink():
            raise ValueError('Destination already exists')
        parent.rename(output)
    print(f'STAGE OK: {output} (no server changes)')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--allow-ip', action='append', required=True, help='Exact public client IP; repeat for IPv4/IPv6.')
    parser.add_argument('--dry-run', action='store_true')
    args = parser.parse_args()
    try:
        allowed_ips = normalize_ips(args.allow_ip)
    except ValueError as exc:
        parser.error(str(exc))
    root = Path(__file__).resolve().parents[1]
    output = args.output.expanduser().resolve()
    if root == output or root in output.parents or output.exists() or not output.parent.is_dir():
        parser.error('Choose a new output directory outside the repo with an existing parent.')
    names = private_files(root)
    print(f'Private allowlist: {len(names)} files; public account routes: {len(ENDPOINTS)}; billing routes: {len(BILLING_ENDPOINTS) + 1}; key routes: {len(KEY_ENDPOINTS)}.')
    print(f'Output: {output}. No .env, vendor or credentials included.')
    if args.dry_run:
        print('DRY RUN OK — no build, no files created, no upload.')
        return
    if subprocess.check_output(['git','status','--porcelain'],cwd=root,text=True).strip():
        parser.error('Commit reviewed changes before building a release.')
    subprocess.run(['npm','ci','--ignore-scripts'], cwd=root/'frontend', check=True)
    subprocess.run(['npm','test'], cwd=root/'frontend', check=True)
    stage(root, output, allowed_ips)


if __name__ == '__main__':
    main()
