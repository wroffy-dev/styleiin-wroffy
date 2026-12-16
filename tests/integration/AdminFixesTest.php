<?php

declare(strict_types=1);

use App\Builder\Elements;
use App\Builder\Layout;
use App\Builder\Renderer;
use App\Cms\Blocks;
use App\Core\DB;
use App\Core\Request;
use App\Core\ValidationException;
use App\Services\Redirects;

/*
 * Fixes from the admin panel audit (docs/styleiin/08-ADMIN-PANEL-AUDIT.md):
 * custom scripts held back from Admin, no sample claims in new sections, hidden
 * elements left out of the page, system addresses kept out of redirects and the
 * 404 log, and a search that covers media.
 */

test('custom scripts need their own permission, which only Super Admin holds by default', function (): void {
    $admin = (int) DB::value("SELECT id FROM roles WHERE slug = 'admin'");
    $held = DB::column('SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?', [$admin]);
    assert_true(in_array('marketing.manage', $held, true), 'Admin still manages the vendor tags');
    assert_false(in_array('marketing.scripts', $held, true), 'Admin cannot add code that runs on every public page');

    $script = ['name' => 'Chat widget', 'placement' => 'BODY_END', 'environment' => 'ALL', 'is_active' => '1', 'code' => '<script>/* vendor */</script>'];
    sign_in_as('admin');
    assert_same(403, dispatch(fake_request('POST', '/admin/marketing/scripts', $script))->status);
    assert_same(0, (int) DB::value("SELECT COUNT(*) FROM tracking_scripts WHERE name = 'Chat widget'"));
    $page = dispatch(fake_request('GET', '/admin/marketing'));
    assert_same(200, $page->status);
    assert_not_contains('name="code"', $page->body, 'no script form without the permission');

    sign_in_as('super-admin');
    dispatch(fake_request('POST', '/admin/marketing/scripts', $script));
    assert_same(1, (int) DB::value("SELECT COUNT(*) FROM tracking_scripts WHERE name = 'Chat widget'"));
});

test('new sections and builder elements start with placeholders, not sample claims', function (): void {
    $text = '';
    foreach (array_keys(Blocks::all()) as $type) {
        $text .= json_encode(Blocks::defaults($type), JSON_UNESCAPED_UNICODE) . "\n";
    }
    foreach (array_keys(Elements::all()) as $type) {
        foreach (Elements::controls($type) as $control) {
            $text .= json_encode($control['default'] ?? null, JSON_UNESCAPED_UNICODE) . "\n";
        }
    }
    foreach (['Choose your plan', 'Compare plans', 'Write something here', '"Storage"', 'Happy customers', 'Trusted by', '99.9', '24/7', 'award-winning'] as $claim) {
        assert_not_contains($claim, $text, "default text \"$claim\"");
    }
});

test('an element hidden on every device is left out of the page, but stays in the editor', function (): void {
    $layout = Layout::normalize(['elements' => [['type' => 'container', 'children' => [
        ['type' => 'heading', 'settings' => ['title' => 'Old banner title', 'tag' => 'h1', '_hide_desktop' => true, '_hide_tablet' => true, '_hide_mobile' => true]],
        ['type' => 'heading', 'settings' => ['title' => 'Mobile only title', 'tag' => 'h2', '_hide_desktop' => true, '_hide_tablet' => true]],
    ]]]]);
    $site = Renderer::render($layout, ['editor' => false])['html'];
    assert_not_contains('Old banner title', $site);
    assert_not_contains('<h1', $site, 'a hidden heading cannot take the page\'s h1');
    assert_contains('Mobile only title', $site, 'hidden on some devices only: still rendered');
    assert_contains('Old banner title', Renderer::render($layout, ['editor' => true])['html']);
});

test('redirects never start from an admin or system address, and those 404s are not logged', function (): void {
    foreach (['/admin', '/admin/pages', '/auth/login', '/media/2026/01/a.jpg', '/forms/contact', '/preview/abc'] as $path) {
        assert_true(Redirects::isSystemPath($path), $path);
        assert_throws(ValidationException::class, fn () => Redirects::save(['source' => $path, 'destination' => '/']));
    }
    foreach (['/about', '/administration-services', '/media-kit'] as $path) {
        assert_false(Redirects::isSystemPath($path), $path);
    }
    Redirects::recordNotFound(fake_request('GET', '/admin/no-such-screen'));
    Redirects::recordNotFound(fake_request('GET', '/no-such-page'));
    assert_same(0, (int) DB::value("SELECT COUNT(*) FROM not_found_log WHERE path LIKE '/admin%'"));
    assert_same(1, (int) DB::value("SELECT COUNT(*) FROM not_found_log WHERE path = '/no-such-page'"));
});

test('admin search finds media by its description', function (): void {
    sign_in_as('super-admin');
    DB::insert('media', ['filename' => 'gate.jpg', 'storage_key' => '2026/01/gate-0123456789ab.jpg', 'url' => '/media/2026/01/gate-0123456789ab.jpg',
        'provider' => 'local', 'mime_type' => 'image/jpeg', 'kind' => 'image', 'size' => 1000, 'alt_text' => 'Speaker grill zqxv sample']);
    $req = new Request('GET', '/admin/search', ['q' => 'zqxv'], [], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'tests', 'HTTP_HOST' => 'localhost'], []);
    $res = dispatch($req);
    assert_same(200, $res->status);
    assert_contains('Speaker grill zqxv sample', $res->body);
    assert_contains('/admin/media?item=', $res->body);
});
