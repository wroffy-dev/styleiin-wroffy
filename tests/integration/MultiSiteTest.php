<?php

declare(strict_types=1);

use App\Cms\Blocks;
use App\Cms\Design;
use App\Core\Config;
use App\Core\DB;
use App\Core\Installation;
use App\Core\Request;
use App\Core\Session;
use App\Core\Sites;
use App\Core\ValidationException;
use App\Services\Cron;
use App\Services\SiteManager;

/*
 * One installation, several websites, one database each, one admin.
 *
 * Needs two extra empty databases next to the test database:
 * "<test db>_b" and "<test db>_c" (CI creates them). They are wiped here.
 */

/** A database config for one of the extra test databases. */
$extraDb = static fn (string $suffix): array => ['database' => config('database.database') . '_' . $suffix] + (array) config('database');

$wipe = static function (array $db): void {
    $pdo = DB::connect(Sites::databaseConfig($db));
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $pdo->exec("DROP TABLE `$t`");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
};

/** Request for a given domain. */
$on = static function (string $host, string $method, string $path, array $body = []): Request {
    return new Request($method, $path, [], $body, [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'tests', 'HTTP_HOST' => $host], []);
};

/** Remove the per-site storage folders a test created. */
$cleanStorage = static function (): void {
    foreach (['beta', 'gamma'] as $key) {
        $root = BASE_PATH . '/storage/sites/' . $key;
        foreach (['uploads', 'backups'] as $d) {
            @rmdir($root . '/' . $d);
        }
        @rmdir($root);
    }
    @rmdir(BASE_PATH . '/storage/sites');
};

/**
 * Run $fn in a throwaway two-site installation: "main" (the test database,
 * on localhost) and "beta" (the _b database, on beta.example.test), or, with
 * $register = false, the main site alone. Restores the normal test setup.
 */
$withSites = static function (callable $fn, bool $register = true) use ($extraDb, $wipe, $cleanStorage): void {
    $app = config('app');
    $db = config('database');
    $file = BASE_PATH . '/storage/cache/installed-test-' . bin2hex(random_bytes(4)) . '.php';
    $dbB = $extraDb('b'); // before the installation file is swapped: config() reloads from it
    try {
        $wipe($dbB);
    } catch (Throwable $e) {
        fwrite(STDERR, "\n  multi-site tests skipped: create the database \"{$db['database']}_b\" and \"{$db['database']}_c\" ({$e->getMessage()})\n");
        return;
    }
    try {
        Installation::useFile($file);
        $values = [
            'url' => 'http://localhost', 'key' => $app['key'], 'cron_secret' => str_repeat('c', 48),
            'login_path' => $app['login_path'], 'timezone' => 'Asia/Kolkata', 'database' => $db,
        ];
        if ($register) {
            $values += ['primary' => 'main', 'sites' => [
                'main' => ['name' => 'Main Co', 'hosts' => [], 'storage_dir' => ''],
                'beta' => ['name' => 'Beta Works', 'url' => 'https://beta.example.test', 'hosts' => ['beta-alias.example.test'],
                    'database' => $dbB, 'storage_dir' => 'sites/beta'],
            ]];
        }
        Installation::write($values);
        Config::set('app.env', 'testing');
        Config::set('app.debug', false);
        Config::set('database', $db);
        DB::setPdo(null);
        if ($register) {
            $setup = Sites::each(static function (): void {
                App\Core\Migrator::migrate();
                App\Core\Permissions::sync();
                DB::query("INSERT INTO countries (name, code, slug, currency, currency_symbol, is_default, is_active, is_published, settings) VALUES ('India', 'IN', '', 'INR', '₹', 1, 1, 1, '{}')");
                App\Core\Installation::storeKeyCheck();
            }, ['beta']);
            if ($setup['beta'] instanceof Throwable) {
                throw $setup['beta'];
            }
            Sites::replicateIdentity();
        }
        $fn();
    } finally {
        foreach (glob(BASE_PATH . '/storage/cache/installed-test-*') ?: [] as $f) {
            @unlink($f);
        }
        Installation::useFile($GLOBALS['__installation_file'] ?? null); // the test runner's installation
        Config::set('app', $app);
        Config::set('database', $db);
        DB::setPdo(null);
        Sites::reset();
        Session::forget(Sites::SESSION_KEY);
        App\Services\Settings::flush();
        App\Services\Countries::reset();
        $cleanStorage();
    }
};

/** Put a published page with a heading into the active site's database. */
$pageHere = static function (string $slug, string $title, string $heading): void {
    $country = (int) DB::value("SELECT id FROM countries WHERE code = 'IN'");
    $id = DB::insert('pages', ['country_id' => $country, 'title' => $title, 'slug' => $slug, 'status' => 'PUBLISHED', 'published_at' => now()]);
    DB::insert('page_sections', ['page_id' => $id, 'block_type' => 'hero', 'sort_order' => 0,
        'content' => Blocks::normalize('hero', ['heading' => $heading] + Blocks::defaults('hero')), 'settings' => Design::defaults()]);
};

test('a single-site installation answers on any domain, exactly as before', function () use ($withSites): void {
    $withSites(function (): void {
        assert_false(Sites::multi());
        assert_same('main', Sites::forHost('anything.example.com'));
        assert_same(['main'], array_keys(Sites::all()));
        assert_same(BASE_PATH . '/storage/uploads', Sites::dirs(Sites::all()['main'])[0], 'uploads stay where they were');
    }, false);
});

test('the domain picks the site, and unknown domains get nothing', function () use ($withSites): void {
    $withSites(function (): void {
        assert_same('main', Sites::forHost('localhost'));
        assert_same('beta', Sites::forHost('beta.example.test'));
        assert_same('beta', Sites::forHost('www.beta.example.test'), 'the www twin of the address');
        assert_same('beta', Sites::forHost('BETA-ALIAS.example.test:8443'), 'extra domains, any case, any port');
        assert_same(null, Sites::forHost('evil.example.com'));
    });
});

test('each domain serves its own database\'s pages only', function () use ($withSites, $on, $pageHere): void {
    $withSites(function () use ($on, $pageHere): void {
        Sites::activate('beta');
        $pageHere('only-on-beta', 'Beta page', 'Hello from Beta');
        Sites::activate('main');

        $res = dispatch($on('beta.example.test', 'GET', '/only-on-beta'));
        assert_same(200, $res->status);
        assert_contains('Hello from Beta', $res->body);
        Sites::activate('main');

        assert_same(404, dispatch($on('localhost', 'GET', '/only-on-beta'))->status, 'not on the main site');
        Sites::activate('main');

        $res = dispatch($on('evil.example.com', 'GET', '/only-on-beta'));
        assert_same(404, $res->status);
        assert_same('Not found.', $res->body, 'an unknown domain gets a bare 404, no site at all');
        Sites::activate('main');
    });
});

test('the admin and sign-in answer only on the primary site\'s domain', function () use ($withSites, $on): void {
    $withSites(function () use ($on): void {
        sign_in_as('super-admin');
        Sites::replicateIdentity();
        assert_same(404, dispatch($on('beta.example.test', 'GET', '/admin'))->status);
        Sites::activate('main');
        assert_same(404, dispatch($on('beta.example.test', 'GET', (string) config('app.login_path')))->status);
        Sites::activate('main');
        assert_same(200, dispatch($on('localhost', 'GET', '/admin'))->status);
        Sites::activate('main');
    });
});

test('the switcher moves the admin to another site\'s database', function () use ($withSites, $on, $pageHere): void {
    $withSites(function () use ($on, $pageHere): void {
        Sites::activate('beta');
        $pageHere('beta-about', 'Beta Only Page', 'x');
        Sites::activate('main');
        sign_in_as('super-admin');
        Sites::replicateIdentity();

        assert_not_contains('Beta Only Page', dispatch($on('localhost', 'GET', '/admin/pages'))->body);
        Sites::activate('main');
        $res = dispatch($on('localhost', 'POST', '/admin/sites/switch', ['site' => 'beta']));
        assert_same(303, $res->status);
        Sites::activate('main');
        $res = dispatch($on('localhost', 'GET', '/admin/pages'));
        assert_same(200, $res->status);
        assert_contains('Beta Only Page', $res->body);
        assert_contains('site-switch', $res->body, 'the switcher is in the top bar');
        Sites::activate('main');

        // Staff and roles stay in the primary database whichever site is selected.
        $res = dispatch($on('localhost', 'GET', '/admin/staff'));
        assert_same(200, $res->status);
        Sites::activate('main');
        $other = (int) DB::value("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.slug = 'sales' AND u.deleted_at IS NULL LIMIT 1")
            ?: (int) DB::insert('users', ['email' => 'site-sales@test.local', 'name' => 'Sales', 'role_id' => (int) DB::value("SELECT id FROM roles WHERE slug = 'sales'"), 'status' => 'ACTIVE']);
        $res = dispatch($on('localhost', 'GET', '/admin/staff/' . $other));
        assert_contains('Websites', $res->body, 'site access on the staff form');
        assert_contains('value="beta"', $res->body);
        Sites::activate('main');

        $res = dispatch($on('localhost', 'GET', '/admin/sites'));
        assert_same(200, $res->status);
        assert_contains('Beta Works', $res->body);
        assert_contains('Primary', $res->body);
        Sites::activate('main');
        $res = dispatch($on('localhost', 'GET', '/admin/sites/beta'));
        assert_same(200, $res->status);
        assert_contains('beta.example.test', $res->body);
        $password = (string) config('database.password');
        assert_true((bool) preg_match('/<input[^>]*name="db_pass"[^>]*>/', $res->body, $field), 'the password field is on the form');
        assert_contains('value=""', $field[0], 'the database password field is always empty');
        if ($password !== '' && $password !== (string) config('database.username')) {
            // Where the password is also the user name (CI: root / root) the name may rightly be shown.
            assert_not_contains($password, $res->body, 'the database password is never shown');
        }
        Sites::activate('main');
        assert_same(200, dispatch($on('localhost', 'GET', '/admin/sites/new'))->status);
        Sites::activate('main');
    });
});

test('staff only reach the sites they were given', function () use ($withSites, $on, $pageHere): void {
    $withSites(function () use ($on, $pageHere): void {
        Sites::activate('beta');
        $pageHere('beta-team', 'Beta Team Page', 'x');
        Sites::activate('main');
        $boss = sign_in_as('super-admin');
        $editor = sign_in_as('content-marketing');
        Sites::replicateIdentity();

        assert_same(403, dispatch($on('localhost', 'GET', '/admin/pages'))->status, 'no site granted yet');
        Sites::activate('main');
        assert_same(403, dispatch($on('localhost', 'POST', '/admin/sites/switch', ['site' => 'beta']))->status);
        Sites::activate('main');

        SiteManager::saveAccess((int) $editor['id'], ['beta'], $boss);
        assert_same(['beta'], Sites::accessFor($editor));
        $res = dispatch($on('localhost', 'GET', '/admin/pages'));
        assert_same(200, $res->status);
        assert_contains('Beta Team Page', $res->body, 'their only site opens by itself');
        Sites::activate('main');
        assert_same(403, dispatch($on('localhost', 'POST', '/admin/sites/switch', ['site' => 'main']))->status);
        Sites::activate('main');
        assert_same(403, dispatch($on('localhost', 'GET', '/admin/sites'))->status, 'only Super Admin manages sites');
        Sites::activate('main');
    });
});

test('the authenticator switch covers every site, whichever one is being edited', function () use ($withSites, $on): void {
    $withSites(function () use ($on): void {
        $boss = sign_in_as('super-admin');
        DB::update('auth_sessions', ['mfa_verified_at' => null], ['user_id' => $boss['id']]);
        App\Core\Auth::reset();
        Session::put(Sites::SESSION_KEY, 'beta');
        $res = dispatch($on('localhost', 'POST', '/admin/settings/system/security', ['two_factor_login' => '1']));
        assert_same('/admin/settings#system', $res->headers['Location'] ?? null);
        Sites::activate('main');
        App\Core\Auth::reset();
        assert_same('/auth/verify-2fa', dispatch($on('localhost', 'GET', '/admin'))->headers['Location'] ?? null);
    });
});

test('staff copies in other site databases carry no passwords or MFA secrets', function () use ($withSites): void {
    $withSites(function (): void {
        $u = sign_in_as('admin');
        DB::update('users', ['two_factor_secret' => 'secret-value'], ['id' => $u['id']]);
        Sites::replicateIdentity();
        $beta = Sites::connection('beta');
        $copy = $beta->query('SELECT * FROM users WHERE id = ' . (int) $u['id'])->fetch(PDO::FETCH_ASSOC);
        assert_same($u['email'], $copy['email']);
        assert_same(null, $copy['password_hash']);
        assert_same(null, $copy['two_factor_secret']);
        assert_same(0, (int) $beta->query('SELECT COUNT(*) FROM users WHERE password_hash IS NOT NULL')->fetchColumn());
        assert_same((int) DB::value('SELECT COUNT(*) FROM users'), (int) $beta->query('SELECT COUNT(*) FROM users')->fetchColumn());
        assert_same((int) DB::value('SELECT COUNT(*) FROM role_permissions'), (int) $beta->query('SELECT COUNT(*) FROM role_permissions')->fetchColumn());

        // Gone from the primary: gone from the copies.
        DB::delete('auth_sessions', ['user_id' => $u['id']]);
        DB::delete('users', ['id' => $u['id']]);
        Sites::replicateIdentity();
        assert_same(0, (int) $beta->query('SELECT COUNT(*) FROM users WHERE id = ' . (int) $u['id'])->fetchColumn());
    });
});

test('adding a site prepares its own database and refuses shared or foreign ones', function () use ($withSites, $extraDb, $wipe): void {
    $withSites(function () use ($extraDb, $wipe): void {
        $boss = sign_in_as('super-admin');
        $c = $extraDb('c');
        $wipe($c);
        $form = static fn (array $extra = []): array => $extra + [
            'key' => 'gamma', 'name' => 'Gamma Ltd', 'url' => 'https://gamma.example.test', 'hosts' => '',
            'db_host' => $c['host'], 'db_port' => (string) $c['port'], 'db_name' => $c['database'], 'db_user' => $c['username'], 'db_pass' => $c['password'],
        ];
        $error = static function (array $in) use ($boss): array {
            try {
                SiteManager::add($in, $boss);
            } catch (ValidationException $e) {
                return $e->errors;
            }
            throw new AssertionFailed('Expected the site to be refused');
        };

        assert_true(isset($error($form(['key' => 'switch']))['key']), 'reserved key');
        assert_true(isset($error($form(['key' => 'beta']))['key']), 'key in use');
        assert_true(isset($error($form(['url' => 'https://www.beta.example.test']))['url']), 'domain of another site');
        assert_true(isset($error($form(['hosts' => 'beta-alias.example.test']))['hosts']), 'extra domain of another site');
        assert_true(isset($error($form(['db_name' => config('database.database')]))['db_name']), 'the primary database');
        assert_true(isset($error($form(['db_name' => $extraDb('b')['database']]))['db_name']), 'another site\'s database');

        $pdo = DB::connect(Sites::databaseConfig($c));
        $pdo->exec('CREATE TABLE someone_elses (id INT)');
        assert_contains('not empty', implode(' ', $error($form())), 'a database with other data');
        $pdo->exec('DROP TABLE someone_elses');
        assert_same(null, Sites::get('gamma'), 'refusals leave the registry alone');

        assert_same('gamma', SiteManager::add($form(), $boss));
        assert_same('gamma', Sites::forHost('gamma.example.test'));
        assert_same('main', Sites::current(), 'the admin is back on the primary database');
        assert_true((int) $pdo->query("SELECT COUNT(*) FROM users WHERE id = " . (int) $boss['id'])->fetchColumn() === 1, 'staff copied');
        assert_same(1, (int) $pdo->query('SELECT COUNT(*) FROM countries')->fetchColumn(), 'one market');
        // Compared decoded: a MySQL JSON column hands it back re-formatted ({"company_name": "Gamma Ltd"}).
        assert_same(['company_name' => 'Gamma Ltd'], json_decode((string) $pdo->query("SELECT settings FROM countries")->fetchColumn(), true), 'no invented contact details');
        assert_contains('Gamma Ltd', (string) $pdo->query("SELECT data FROM settings WHERE `group` = 'website'")->fetchColumn());
        assert_true(is_dir(BASE_PATH . '/storage/sites/gamma/uploads'), 'own upload folder');

        // Removing keeps the database.
        SiteManager::remove('gamma');
        assert_same(null, Sites::get('gamma'));
        assert_same(null, Sites::forHost('gamma.example.test'));
        assert_true((int) $pdo->query('SELECT COUNT(*) FROM pages')->fetchColumn() >= 0, 'tables are still there');
        assert_throws(ValidationException::class, fn () => SiteManager::remove('main'), 'the primary cannot be removed');

        // An earlier site database of this installation can be added back.
        assert_same('gamma', SiteManager::add($form(), $boss));
        $wipe($c);
    });
});

test('turning one site into several keeps everyone on the original site', function () use ($withSites, $extraDb, $wipe): void {
    $withSites(function () use ($extraDb, $wipe): void {
        $boss = sign_in_as('super-admin');
        $sales = sign_in_as('sales');
        $c = $extraDb('c');
        $wipe($c);
        assert_false(Sites::multi());
        SiteManager::add(['key' => 'gamma', 'name' => 'Gamma Ltd', 'url' => 'https://gamma.example.test', 'hosts' => '',
            'db_host' => $c['host'], 'db_port' => (string) $c['port'], 'db_name' => $c['database'], 'db_user' => $c['username'], 'db_pass' => $c['password']], $boss);
        assert_true(Sites::multi());
        assert_same(['main', 'gamma'], array_keys(Sites::all()));
        assert_same(['main'], Sites::accessFor($sales), 'existing staff keep the original site, and only that');
        assert_same('localhost', parse_url(Sites::all()['main']['url'], PHP_URL_HOST));
        $wipe($c);
    }, false);
});

test('cron and database updates run for every site', function () use ($withSites): void {
    $withSites(function (): void {
        $log = Cron::runAll();
        assert_true((bool) preg_grep('/^main: publish scheduled content/', $log));
        assert_true((bool) preg_grep('/^beta: publish scheduled content/', $log));
        $result = Sites::migrateAll();
        assert_same(['main', 'beta'], array_keys($result));
        assert_same([], $result['beta']);
        assert_same('main', Sites::current());
    });
});
