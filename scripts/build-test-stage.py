#!/usr/bin/env python3
"""Build a local-only, password-protected TEST staging directory. Never upload."""
import argparse
import json
from pathlib import Path
import shutil
import subprocess
import tempfile

HOST = 'test.3dtilesnederland.nl'
PRIVATE = '/home/u310942610/private/3dtilesnederland.nl/test'
ENDPOINTS = ('csrf', 'register', 'verify-email', 'resend-verification',
             'login', 'logout', 'me', 'forgot-password', 'reset-password')
STATIC_SUFFIXES = {'.html', '.css', '.js', '.mjs', '.webp', '.png', '.jpg', '.jpeg', '.json'}
HTACCESS = r'''# 3DTilesNederland TEST only; do not install on the main domain.
<FilesMatch "\.(php4|php5|php3|php2|php|phtml)$">
    SetHandler application/x-lsphp83
</FilesMatch>
Options -Indexes
DirectoryIndex index.html
RewriteEngine On
RewriteCond %{HTTP_HOST} !^test\.3dtilesnederland\.nl$ [NC]
RewriteRule ^ - [F,L]
AuthType Basic
AuthName "3DTilesNederland TEST"
AuthUserFile /home/u310942610/private/3dtilesnederland.nl/test/.htpasswd
Require valid-user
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


def wrapper(endpoint):
    if endpoint not in ENDPOINTS:
        raise ValueError('Not an allowed endpoint')
    return f'''<?php
declare(strict_types=1);
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
header('Cache-Control: no-store');
if (strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) !== '{HOST}'
    || !in_array(PHP_SAPI, ['litespeed','fpm-fcgi','cgi-fcgi','apache2handler'], true)
    || empty($_SERVER['REMOTE_USER'])) {{
    http_response_code(403);
    exit;
}}
if (!putenv('DEPLOYMENT_ENV=test')) {{ http_response_code(503); exit; }}
define('TILES_TEST_ENTRYPOINT', true);
require '{PRIVATE}/app/api/account/{endpoint}.php';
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
    for name in ('composer.json', 'composer.lock', 'scripts/migrate.php', 'scripts/seed.php', 'scripts/lib/sql-parser.php'):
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


def stage(root, output):
    private = private_files(root)
    dist = root / 'frontend/dist'
    static = static_files(dist)
    with tempfile.TemporaryDirectory(prefix='.tiles-stage-', dir=output.parent) as temp:
        parent = Path(temp) / 'release'
        pub, app = parent / 'public', parent / 'private/app'
        copy(root, app, private)
        copy(dist, pub, static)
        (pub / '.htaccess').write_text(HTACCESS)
        (pub / 'robots.txt').write_text('User-agent: *\nDisallow: /\n')
        (pub / 'api/account').mkdir(parents=True, exist_ok=True)
        for endpoint in ENDPOINTS:
            (pub / 'api/account' / (endpoint + '.php')).write_text(wrapper(endpoint))
        (parent / 'manifest.json').write_text(json.dumps({
            'stage': 'test-accounts-1', 'host': HOST, 'private_target': PRIVATE + '/app',
            'public_target': '/home/u310942610/domains/3dtilesnederland.nl/public_html/test',
            'git_commit': subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=root, text=True).strip(),
            'private_files': len(private), 'static_files': len(static), 'account_routes': list(ENDPOINTS)
        }, indent=2)+'\n')
        if output.exists() or output.is_symlink():
            raise ValueError('Destination already exists')
        parent.rename(output)
    print(f'STAGE OK: {output} (no server changes)')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--dry-run', action='store_true')
    args = parser.parse_args()
    root = Path(__file__).resolve().parents[1]
    output = args.output.expanduser().resolve()
    if root == output or root in output.parents or output.exists() or not output.parent.is_dir():
        parser.error('Choose a new output directory outside the repo with an existing parent.')
    names = private_files(root)
    print(f'Private allowlist: {len(names)} files; public account routes: {len(ENDPOINTS)}.')
    print(f'Output: {output}. No .env, vendor or credentials included.')
    if args.dry_run:
        print('DRY RUN OK — no build, no files created, no upload.')
        return
    if subprocess.check_output(['git','status','--porcelain'],cwd=root,text=True).strip():
        parser.error('Commit reviewed changes before building a release.')
    subprocess.run(['npm','ci','--ignore-scripts'], cwd=root/'frontend', check=True)
    subprocess.run(['npm','test'], cwd=root/'frontend', check=True)
    stage(root, output)


if __name__ == '__main__':
    main()
