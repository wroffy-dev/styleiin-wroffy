<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Config;
use App\Core\DB;
use App\Core\Installation;
use App\Core\Sites;
use App\Core\ValidationException;
use App\Services\Installer;
use App\Services\SitePackages;

/*
 * The websites in deploy/site-packages go live without building or uploading a zip:
 * while installing, when a site is added, and from Admin → Sites.
 */

test('every site package is offered, matched by domain and has a stable stamp', function (): void {
    assert_same(['shypl.in', 'styleiin.com', 'styleiingroup.com'], SitePackages::names());
    assert_same('styleiin.com', SitePackages::forHosts(['www.styleiin.com']));
    assert_same('', SitePackages::forHosts(['styleiin.com.example.test', 'localhost']));
    $stamps = array_map([SitePackages::class, 'stamp'], SitePackages::names());
    assert_same(3, count(array_unique($stamps)));
    assert_same($stamps, array_map([SitePackages::class, 'stamp'], SitePackages::names()));
    assert_throws(ValidationException::class, fn () => SitePackages::load('../../etc', 1), 'only the listed packages');
});

test('acting as a staff account lasts for one call and needs an active account', function (): void {
    Auth::reset();
    App\Core\Session::forget('auth_sid');
    $id = (int) sign_in_as('super-admin')['id'];
    App\Core\Session::forget('auth_sid');
    Auth::reset();
    assert_same(null, Auth::user());
    assert_true(Auth::actAs($id, fn () => Auth::can('pages.create')));
    assert_same(null, Auth::user(), 'nobody is signed in afterwards');
    assert_throws(RuntimeException::class, fn () => Auth::actAs($id, fn () => throw new RuntimeException('x')));
    assert_same(null, Auth::user(), 'nor after a failure');
    DB::update('users', ['status' => 'SUSPENDED'], ['id' => $id]);
    assert_throws(RuntimeException::class, fn () => Auth::actAs($id, fn () => true));
});

test('installing with a website puts its pages live at once and its facts in as drafts', function (): void {
    $app = config('app');
    $db = config('database');
    $file = BASE_PATH . '/storage/cache/installed-test-' . bin2hex(random_bytes(4)) . '.php';
    try {
        Installation::useFile($file);
        Config::set('database', $db);
        Config::set('app.env', 'testing');
        DB::setPdo(null);
        drop_all_tables();
        Auth::reset();
        App\Core\Session::forget('auth_sid');
        $form = [
            'url' => 'https://www.styleiingroup.com', 'db_host' => $db['host'], 'db_port' => (string) $db['port'],
            'db_name' => $db['database'], 'db_user' => $db['username'], 'db_pass' => $db['password'],
            'admin_name' => 'Owner', 'admin_email' => 'owner@example.com',
            'admin_password' => 'CorrectHorse42x', 'admin_password_confirmation' => 'CorrectHorse42x',
            'login_path' => 'team-login', 'timezone' => 'Asia/Kolkata', 'profile' => 'demo', 'demo' => '1',
        ];
        $wrong = assert_throws(ValidationException::class, fn () => Installer::install($form + ['content' => 'nope']));
        assert_true(isset($wrong->errors['content']));

        $result = Installer::install($form + ['content' => 'styleiingroup.com']);
        assert_same('loaded', $result['content']);
        assert_same(null, Auth::user(), 'installing signs nobody in');
        assert_same(8, (int) DB::value("SELECT COUNT(*) FROM pages WHERE status = 'PUBLISHED'"), 'the package\'s pages and no demo pages');
        assert_true((int) DB::value('SELECT COUNT(*) FROM manufacturing_units') === 4);
        assert_same(0, (int) DB::value("SELECT COUNT(*) FROM manufacturing_units WHERE verified = 1 OR status = 'PUBLISHED'"), 'facts wait for a person');
        assert_same(0, (int) DB::value('SELECT COUNT(*) FROM backups'), 'nothing to back up on an empty site');
        assert_same(200, dispatch(fake_request('GET', '/technology-partnerships'))->status);

        $site = (array) Sites::get(Sites::primary());
        assert_same(['styleiingroup.com', 'current'], [SitePackages::state($site)['package'], SitePackages::state($site)['status']]);

        // Later: a new version of the content is one button, with a backup first.
        DB::query("UPDATE settings SET data = JSON_SET(data, '$.stamp', 'older') WHERE `group` = '_content'");
        DB::query("UPDATE pages SET title = 'Changed by hand' WHERE slug = 'about'");
        $media = (int) DB::value('SELECT COUNT(*) FROM media');
        sign_in_as('super-admin');
        $page = dispatch(fake_request('GET', '/admin/sites'));
        assert_contains('New content available', $page->body);
        assert_same(303, dispatch(fake_request('POST', '/admin/sites/' . Sites::primary() . '/content', ['package' => 'styleiingroup.com']))->status);
        assert_not_contains('Changed by hand', (string) DB::value("SELECT title FROM pages WHERE slug = 'about'"));
        assert_same(1, (int) DB::value("SELECT COUNT(*) FROM backups WHERE status = 'COMPLETED' AND type = 'DATABASE'"));
        assert_same($media, (int) DB::value('SELECT COUNT(*) FROM media'), 'loading again stores no second copy of a photo');
        assert_contains('Up to date', dispatch(fake_request('GET', '/admin/sites'))->body);

        sign_in_as('admin');
        assert_same(403, dispatch(fake_request('POST', '/admin/sites/' . Sites::primary() . '/content', ['package' => 'styleiingroup.com']))->status, 'only Super Admin');
    } finally {
        foreach (glob(BASE_PATH . '/storage/cache/installed-test-*') ?: [] as $f) {
            @unlink($f);
        }
        Installation::useFile($GLOBALS['__installation_file'] ?? null);
        Config::set('app', $app);
        Config::set('database', $db);
        DB::setPdo(null);
        Auth::reset();
        App\Services\Settings::flush();
        App\Services\Countries::reset();
        fresh_test_database();
    }
});
