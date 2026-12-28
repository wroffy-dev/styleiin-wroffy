<?php

declare(strict_types=1);

use App\Core\DB;
use App\Services\Settings;

test('Tag Manager is printed live at the top of <head>, with its noscript after <body>', function (): void {
    Settings::save('tracking', ['gtm_enabled' => true, 'gtm_id' => 'GTM-ABC1234', 'ga4_enabled' => true, 'ga4_id' => 'G-TEST12345'], true);
    Settings::flush();
    $html = dispatch(fake_request('GET', '/'))->body;
    $head = substr($html, 0, (int) strpos($html, '</head>'));

    assert_contains("'script','dataLayer','GTM-ABC1234'", $head, 'the standard container snippet');
    assert_true(strpos($head, 'gtm.js?id=') < strpos($head, '<title>'), 'as high in <head> as possible');
    assert_contains('googletagmanager.com/gtag/js?id=G-TEST12345', $head, 'GA4 loads too');
    assert_not_contains('text/plain', $head, 'no tag is held back');
    assert_not_contains("gtag('consent'", $head, 'no consent defaults: the cookie banner is gone');

    $body = substr($html, (int) strpos($html, '<body'));
    assert_true(strpos($body, 'ns.html?id=GTM-ABC1234') < 300, 'the noscript iframe right after <body>');

    Settings::save('tracking', ['gtm_enabled' => false, 'ga4_enabled' => false], true);
    Settings::flush();
    $off = dispatch(fake_request('GET', '/'))->body;
    assert_not_contains('googletagmanager.com/gtm.js', $off);
    assert_not_contains('ns.html?id=', $off);
});

test('the site has no cookie banner, consent cookie or consent setting', function (): void {
    $html = dispatch(fake_request('GET', '/'))->body;
    assert_not_contains('data-consent', $html);
    assert_not_contains('consent-banner', $html);
    assert_not_contains('Cookie settings', $html);
    assert_false(array_key_exists('consent_required', Settings::group('tracking')));
    assert_false(array_key_exists('consent_message', Settings::group('tracking')));
    assert_same(0, (int) DB::value("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tracking_scripts' AND COLUMN_NAME = 'requires_consent'"));
});

test('an active custom script loads on the page, with the CSP nonce', function (): void {
    $id = DB::insert('tracking_scripts', ['name' => 'Tracking test script', 'placement' => 'BODY_END', 'environment' => 'ALL', 'is_active' => 1, 'code' => '<script>window.trackingTest = 1;</script>']);
    try {
        $html = dispatch(fake_request('GET', '/'))->body;
        assert_true((bool) preg_match('#<script nonce="[^"]+">window\.trackingTest = 1;</script>#', $html), 'printed live, not held back');
    } finally {
        DB::query('DELETE FROM tracking_scripts WHERE id = ?', [$id]);
    }
});
