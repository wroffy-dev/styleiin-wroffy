<?php

declare(strict_types=1);

use App\Core\Config;
use App\Services\Wroffy;

test('the Wroffy portal link reports the active site by its own address', function (): void {
    $before = config('app.url');
    $dir = sys_get_temp_dir() . '/wroffy-test-' . bin2hex(random_bytes(4));
    Wroffy::$workDirOverride = $dir;
    Wroffy::reset();
    try {
        Config::set('app.url', 'https://styleiin.wroffy.online/');
        $connector = Wroffy::connector();
        assert_same('styleiin.wroffy.online', $connector->config('domain'), 'domain comes from the site address, not the request');
        assert_same('https://styleiin.wroffy.online', $connector->config('url'));
        assert_same(Wroffy::PRODUCT, $connector->config('product'));
        assert_same('', $connector->config('license_key'), 'keyless: lands under Unassigned installs');
        assert_same($dir . '/' . App\Core\Sites::current(), Wroffy::workDir(), 'each site keeps its own install id and token');
        assert_true(is_dir(Wroffy::workDir()));
        assert_same(Wroffy::PORTAL_URL, Wroffy::portalUrl());
    } finally {
        Config::set('app.url', $before);
        Wroffy::$workDirOverride = null;
        Wroffy::reset();
        array_map('unlink', glob($dir . '/*/*') ?: []);
        array_map('rmdir', glob($dir . '/*') ?: []);
        @rmdir($dir);
    }
});

test('the Wroffy connector ships with the release but its private state does not', function (): void {
    $release = (string) file_get_contents(BASE_PATH . '/deploy/release.php');
    assert_contains("'storage/wroffy'", $release);
    assert_true(is_file(BASE_PATH . '/app/Vendor/wroffy-connector/autoload.php'));
    assert_true(str_contains((string) file_get_contents(BASE_PATH . '/.gitignore'), '/storage/wroffy/'));
});

test('local, test and CI addresses are never reported to the portal', function (): void {
    foreach (['localhost', '127.0.0.1', 'beta.example.test', 'shop.local', 'dev.localhost', 'www.example.com', 'example.com'] as $host) {
        assert_true(Wroffy::isLocalHost($host), "$host is local");
    }
    foreach (['styleiin.wroffy.online', 'shypl.in', 'styleiingroup.com', 'www.styleiin.com'] as $host) {
        assert_false(Wroffy::isLocalHost($host), "$host is reported");
    }
    assert_false(Wroffy::$enabled, 'the test run itself never contacts the portal');
    assert_false(Wroffy::shouldReport());
});
