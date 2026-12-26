#!/usr/bin/env python3
import importlib.util
from pathlib import Path
import unittest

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
        for group, endpoint in [('billing','notification'), ('billing','callback'), ('keys','list'), ('account','account'), ('billing','../account')]:
            with self.assertRaises(ValueError):
                builder.wrapper(endpoint, self.ips, group)

if __name__ == '__main__':
    unittest.main()
