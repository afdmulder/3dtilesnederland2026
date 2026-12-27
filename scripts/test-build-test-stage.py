#!/usr/bin/env python3
import importlib.util
from pathlib import Path
import unittest
import re
import tempfile
from unittest.mock import patch
import json

spec = importlib.util.spec_from_file_location('builder', Path(__file__).with_name('build-test-stage.py'))
builder = importlib.util.module_from_spec(spec)
spec.loader.exec_module(builder)

class StageSecurityTests(unittest.TestCase):
    ips = ('1.1.1.1', '2606:4700:4700::1111')

    def test_exact_addresses(self):
        self.assertEqual(builder.normalize_ips(self.ips + ('1.1.1.1',)), self.ips)
        for bad in ((), ('*',), ('0.0.0.0/0',), ('::/0',), ('127.0.0.1',), ('10.0.0.1',), ('224.0.0.1',), ('::1',), ('2606:4700::1%lo',), ('1.1.1.1\nRequire all granted',)):
            with self.subTest(bad=bad), self.assertRaises(ValueError):
                builder.normalize_ips(bad)

    def test_htaccess_restricts_host_and_ip(self):
        conf = builder.htaccess(self.ips)
        self.assertIn('Require ip 1.1.1.1 2606:4700:4700::1111', conf)
        self.assertIn(r'RewriteCond %{REMOTE_ADDR} !^(1\.1\.1\.1)$ [NC]', conf)
        self.assertIn('RewriteCond %{HTTP_HOST}', conf)
        self.assertEqual(conf.count('RewriteRule ^ - [F,L]'), 2)
        for forbidden in ('AuthUserFile', 'AuthType Basic', 'Require valid-user', 'X-Forwarded-For', 'HTTP_X_REAL_IP', '__IP_ACCESS__'):
            self.assertNotIn(forbidden, conf)
        self.assertIn('application/x-lsphp83', conf)
        self.assertIn('noindex, nofollow', conf)

    def test_all_eleven_wrappers(self):
        self.assertEqual(len(builder.ENDPOINTS), 11)
        for endpoint in builder.ENDPOINTS:
            php = builder.wrapper(endpoint, self.ips)
            self.assertIn("$_SERVER['REMOTE_ADDR']", php)
            self.assertIn("array_map('inet_pton', ['1.1.1.1', '2606:4700:4700::1111'])", php)
            self.assertIn('$remote === false || !in_array($remote, $allowed, true)', php)
            self.assertNotIn('REMOTE_USER', php)
            self.assertNotIn('HTTP_X_', php)
            self.assertIn("'/home/u310942610/private/3dtilesnederland.nl/test/app/api/account/" + endpoint + ".php'", php)
            self.assertIn("define('TILES_TEST_ENTRYPOINT', true)", php)
            self.assertIn("putenv('DEPLOYMENT_ENV=test')", php)
            self.assertLess(php.index('http_response_code(403)'), php.index('require '))
        for endpoint in ['billing','google-link']:
            with self.assertRaises(ValueError):
                builder.wrapper(endpoint, self.ips)

    def test_billing_only_account_route(self):
        self.assertEqual(builder.BILLING_ENDPOINTS, ('account',))
        php = builder.wrapper('account', self.ips, 'billing')
        self.assertIn('/app/api/billing/account.php', php)
        self.assertIn("define('TILES_TEST_ENTRYPOINT', true)", php)
        self.assertIn('$remote === false || !in_array($remote, $allowed, true)', php)
        self.assertLess(php.index('http_response_code(403)'), php.index('require '))
        for group, endpoint in [('billing','notification'), ('billing','callback'), ('keys','notification'), ('account','account'), ('billing','../account')]:
            with self.assertRaises(ValueError):
                builder.wrapper(endpoint, self.ips, group)

    def test_private_key_sync_and_explicit_http_allowlist(self):
        names = {str(p) for p in builder.private_files(Path(__file__).resolve().parents[1])}
        for name in ('lib/ApiKeyRuntime.php', 'lib/ApiKeyWebRuntime.php', 'scripts/sync-api-keys.php',
                     'scripts/sync-test-api-keys.php'):
            self.assertIn(name, names)
        self.assertNotIn('.env.test', names)
        self.assertNotIn('scripts/test-api-key-runtime.php', names)
        self.assertNotIn('scripts/test-api-key-web-runtime.php', names)
        self.assertEqual(len(builder.KEY_ENDPOINTS), 13)
        self.assertEqual({f'api/keys/{endpoint}.php' for endpoint in builder.KEY_ENDPOINTS},
                         {name for name in names if name.startswith('api/keys/')})
        for endpoint in builder.KEY_ENDPOINTS:
            php = builder.wrapper(endpoint, self.ips, 'keys')
            self.assertIn("$_SERVER['REMOTE_ADDR']", php)
            self.assertIn("$remote === false || !in_array($remote, $allowed, true)", php)
            self.assertIn("define('TILES_TEST_ENTRYPOINT', true)", php)
            self.assertIn("define('TILES_TEST_KEY_ENTRYPOINT', true)", php)
            self.assertIn("putenv('DEPLOYMENT_ENV=test')", php)
            self.assertIn(f"!== '/api/keys/{endpoint}.php'", php)
            self.assertIn(f"'/home/u310942610/private/3dtilesnederland.nl/test/app/api/keys/{endpoint}.php'", php)
            self.assertNotIn('HTTP_X_', php)
            self.assertLess(php.index('http_response_code(403)'), php.index('require '))
        for endpoint in ('../scripts/sync-test-api-keys', 'origins/../list', 'list.php', 'LIST', '/list',
                         'datasets/notification', 'sync-api-keys', 'notification'):
            with self.assertRaises(ValueError):
                builder.wrapper(endpoint, self.ips, 'keys')
        self.assertNotIn('TILES_TEST_KEY_ENTRYPOINT', builder.wrapper('account',self.ips,'billing'))
        self.assertNotIn('TILES_TEST_KEY_ENTRYPOINT', builder.callback_wrapper())

    def test_stage_writes_only_explicit_key_routes(self):
        # Exercise the actual stage writer without a server or a real Git checkout.
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp) / 'fixture'
            app_source = root / 'api/keys'
            for endpoint in builder.KEY_ENDPOINTS:
                path = app_source / (endpoint + '.php')
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text('<?php // private fixture')
            dist = root / 'frontend/dist'
            (dist / 'account').mkdir(parents=True)
            (dist / 'index.html').write_text('index')
            (dist / 'account/index.html').write_text('account')
            output = Path(tmp) / 'stage'
            private = [Path('api/keys') / (endpoint + '.php') for endpoint in builder.KEY_ENDPOINTS]
            with patch.object(builder, 'private_files', return_value=private), \
                 patch.object(builder.subprocess, 'check_output', return_value='fixture-commit'):
                builder.stage(root,output,self.ips)
            keys = output / 'public/api/keys'
            actual = {str(f.relative_to(keys)) for f in keys.rglob('*.php')}
            self.assertEqual(actual, {endpoint+'.php' for endpoint in builder.KEY_ENDPOINTS})
            for endpoint in builder.KEY_ENDPOINTS:
                self.assertEqual((keys/(endpoint+'.php')).read_text(), builder.wrapper(endpoint,self.ips,'keys'))
            manifest = json.loads((output/'manifest.json').read_text())
            self.assertEqual(manifest['key_routes'], list(builder.KEY_ENDPOINTS))
            self.assertEqual(manifest['stage'],'test-accounts-4-key-management')
            self.assertEqual(manifest['billing_routes'], ['account','notification'])
            self.assertEqual((output/'public/.htaccess').read_text(),builder.htaccess(self.ips))

    def test_exact_callback_exception(self):
        conf = builder.htaccess(self.ips)
        self.assertIn('<Files "notification.php">\n    Require all granted\n</Files>', conf)
        self.assertEqual(conf.count('Require all granted'), 1)
        self.assertIn(r'RewriteCond %{REQUEST_URI} !^/api/billing/notification\.php$ [OR]', conf)
        self.assertIn('RewriteCond %{REQUEST_METHOD} !^POST$ [OR]', conf)
        self.assertIn('RewriteCond %{QUERY_STRING} !^$\nRewriteRule ^ - [F,L]', conf)
        # Interpret the generated RewriteCond groups to check the IP/host matrix.
        def denied(host, ip, path, method, query=''):
            vals = dict(HTTP_HOST=host, REMOTE_ADDR=ip, REQUEST_URI=path,
                        REQUEST_METHOD=method, QUERY_STRING=query)
            groups, group = [], []
            for line in conf.splitlines():
                if line.startswith('RewriteCond '):
                    m = re.fullmatch(r'RewriteCond %{(\w+)} (!?)(\S+)(?: \[([^]]+)\])?', line)
                    key, neg, pattern, flag = m.groups()
                    result = re.search(pattern, vals[key], re.I if flag == 'NC' else 0) is not None
                    group.append(not result if neg else result)
                    if flag != 'OR':
                        groups.append(any(group))
                        group = []
                elif line == 'RewriteRule ^ - [F,L]':
                    if all(groups):
                        return True
                    groups = []
            return False
        host = builder.HOST
        path = builder.CALLBACK_PATH
        for ip in (*self.ips, '8.8.8.8'):
            self.assertFalse(denied(host, ip, path, 'POST'))
            self.assertTrue(denied('3dtilesnederland.nl',ip,path,'POST'))
        for method in ('GET','HEAD','PUT','OPTIONS','DELETE'):
            self.assertTrue(denied(host,'8.8.8.8',path,method))
        for bad in ('/', '/api/billing/account.php', '/assets/site.css',
                    '/api/account/login.php', '/other/notification.php',
                    *('/api/keys/'+e+'.php' for e in builder.KEY_ENDPOINTS),
                    path+'/', path+'/extra', path.upper()):
            self.assertTrue(denied(host,'8.8.8.8',bad,'POST'))
        self.assertTrue(denied(host,'8.8.8.8',path,'POST','extra=1'))
        self.assertFalse(denied(host,self.ips[0],'/','GET'))

    def test_dedicated_callback_wrapper(self):
        php = builder.callback_wrapper()
        self.assertIn("define('TILES_TEST_BILLING_CALLBACK_ENTRYPOINT', true)", php)
        self.assertNotIn("define('TILES_TEST_ENTRYPOINT', true)", php)
        self.assertIn("($_SERVER['REQUEST_URI'] ?? '') !== '/api/billing/notification.php'", php)
        self.assertIn("($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'", php)
        self.assertIn("$_SERVER['HTTP_HOST']", php)
        self.assertIn("putenv('DEPLOYMENT_ENV=test')", php)
        self.assertIn('/app/api/billing/notification.php', php)
        self.assertNotIn('HTTP_X_', php)
        self.assertLess(php.index('http_response_code(403)'), php.index('require '))
        self.assertEqual(builder.CALLBACK_ENDPOINT, 'notification')

if __name__ == '__main__':
    unittest.main()
