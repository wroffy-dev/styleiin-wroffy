<?php

declare(strict_types=1);

use App\Core\Sites;
use App\Services\Modules;

test('admin addresses map to the module that owns them', function (): void {
    assert_same('crm', Modules::forPath('/admin/pipeline'));
    assert_same('crm', Modules::forPath('/admin/customers/12'));
    assert_same('crm', Modules::forPath('/admin/leads/5/convert'));
    assert_same(null, Modules::forPath('/admin/leads/5'), 'plain enquiries stay when the CRM is off');
    assert_same('deskzo', Modules::forPath('/admin/settings/deskzo'));
    assert_same('markets', Modules::forPath('/admin/countries'));
    assert_same(null, Modules::forPath('/admin/pages'));
    assert_same(null, Modules::forPath('/admin/pipelines'), 'prefixes match whole path segments only');
});

test('site domains are cleaned and checked', function (): void {
    assert_same(['www.example.com', 'shop.example.in'], Sites::cleanHosts([' WWW.Example.com ', 'shop.example.in', 'https://bad.com', 'bad/path', '', 'www.example.com']));
    assert_same(
        ['beta.example.test', 'www.beta.example.test'],
        Sites::hostsOf(['hosts' => [], 'url' => 'https://beta.example.test'])
    );
    assert_same(
        ['alias.example.test', 'www.example.com', 'example.com'],
        Sites::hostsOf(['hosts' => ['alias.example.test'], 'url' => 'https://www.example.com'])
    );
    assert_true((bool) preg_match(Sites::KEY_PATTERN, 'shypl'));
    assert_false((bool) preg_match(Sites::KEY_PATTERN, 'x'), 'too short');
    assert_false((bool) preg_match(Sites::KEY_PATTERN, '1site'));
    assert_false((bool) preg_match(Sites::KEY_PATTERN, 'Site'));
});

test('only staff, profile, sign-in and sites screens are pinned to the primary database', function (): void {
    assert_true(Sites::isIdentityPath('/admin/staff/3'));
    assert_true(Sites::isIdentityPath('/admin/profile'));
    assert_true(Sites::isIdentityPath('/admin/sites/switch'));
    assert_true(Sites::isIdentityPath('/auth/verify-2fa'));
    assert_false(Sites::isIdentityPath('/admin/staffing'));
    assert_false(Sites::isIdentityPath('/admin/pages'));
    assert_false(Sites::isIdentityPath('/admin/settings'));
});

test('every theme preset uses known fonts and valid colours, and ships its stylesheet', function (): void {
    foreach (App\Services\Themes::ALL as $key => $theme) {
        if ($key === 'default') {
            assert_same(null, App\Services\Themes::stylesheet('default'));
            continue;
        }
        assert_true(is_file(BASE_PATH . '/public/assets/' . App\Services\Themes::stylesheet($key)), "$key.css exists");
        foreach (['heading_font', 'body_font'] as $f) {
            if (isset($theme['preset'][$f])) { // a theme may keep the site's own fonts
                assert_true(isset(App\Services\BrandStyle::FONTS[$theme['preset'][$f]]), "$key $f is a known font");
            }
        }
        foreach (array_merge(App\Services\Themes::styles($key), App\Services\Themes::scripts($key)) as $asset) {
            assert_true(is_file(BASE_PATH . '/public/assets/' . $asset), "$key ships $asset");
        }
        foreach ($theme['preset'] as $k => $v) {
            if (str_starts_with($k, 'color_')) {
                assert_same($v, App\Core\Sanitizer::color($v), "$key $k");
            }
        }
    }
});

test('the admin accent accepts a colour and nothing else', function (): void {
    assert_same('', App\Services\BrandStyle::adminAccent(''));
    assert_same('', App\Services\BrandStyle::adminAccent('red;}body{display:none'));
    assert_same('', App\Services\BrandStyle::adminAccent('rgb(1,2,3)'));
    assert_contains('--brand:#12284C;', App\Services\BrandStyle::adminAccent('#12284C'));
});
