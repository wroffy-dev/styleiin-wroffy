<?php

declare(strict_types=1);

use App\Cms\Blocks;
use App\Cms\Design;
use App\Core\DB;
use App\Services\Settings;

/** Run $fn, then put the website, modules and footer settings back as they were. */
$keepSettings = static function (callable $fn): void {
    $website = DB::value("SELECT data FROM settings WHERE `group` = 'website'");
    $modules = DB::value("SELECT data FROM settings WHERE `group` = 'modules'");
    $footer = DB::value("SELECT data FROM settings WHERE `group` = 'footer'");
    try {
        $fn();
    } finally {
        foreach (['website' => $website, 'modules' => $modules, 'footer' => $footer] as $group => $data) {
            if ($data === null || $data === false) {
                DB::query('DELETE FROM settings WHERE `group` = ?', [$group]);
            } else {
                DB::query('UPDATE settings SET data = ? WHERE `group` = ?', [$data, $group]);
            }
        }
        Settings::flush();
    }
};

$themePage = static function (): string {
    $slug = 'theme-check-' . bin2hex(random_bytes(3));
    $country = (int) DB::value("SELECT id FROM countries WHERE code = 'IN'");
    $id = DB::insert('pages', ['country_id' => $country, 'title' => 'Theme check', 'slug' => $slug, 'status' => 'PUBLISHED', 'published_at' => now()]);
    DB::insert('page_sections', ['page_id' => $id, 'block_type' => 'hero', 'sort_order' => 0,
        'content' => Blocks::normalize('hero', ['heading' => 'Precision'] + Blocks::defaults('hero')), 'settings' => Design::defaults()]);
    return '/' . $slug;
};

test('switching a module off hides its menu and its screens', function () use ($keepSettings): void {
    $keepSettings(function (): void {
        sign_in_as('super-admin');
        assert_same(200, dispatch(fake_request('GET', '/admin/pipeline'))->status);
        $res = dispatch(fake_request('POST', '/admin/settings/modules', ['_tab' => 'modules', '_fields' => implode(',', array_keys(App\Services\Modules::ALL)), 'catalogue' => '1', 'popups' => '1']));
        assert_same(303, $res->status);
        Settings::flush();
        assert_false(App\Services\Modules::enabled('crm'));
        assert_true(App\Services\Modules::enabled('catalogue'));
        assert_same(404, dispatch(fake_request('GET', '/admin/pipeline'))->status);
        assert_same(404, dispatch(fake_request('GET', '/admin/cities'))->status);
        $admin = dispatch(fake_request('GET', '/admin'))->body;
        assert_not_contains('href="/admin/pipeline"', $admin);
        assert_contains('Contact enquiries', $admin, 'leads become enquiries when the CRM is off');
        assert_same(200, dispatch(fake_request('GET', '/admin/products'))->status);
    });
});

test('the settings screen has Theme and Modules tabs', function (): void {
    sign_in_as('super-admin');
    $body = dispatch(fake_request('GET', '/admin/settings'))->body;
    assert_contains('id="theme"', $body);
    assert_contains('id="modules"', $body);
    assert_contains('value="corporate-group"', $body);
    assert_contains('name="crm"', $body);
});

test('a theme loads its layer and can set the starting brand', function () use ($keepSettings, $themePage): void {
    $keepSettings(function () use ($themePage): void {
        sign_in_as('super-admin');
        dispatch(fake_request('POST', '/admin/settings/website', ['_tab' => 'theme', 'site_theme' => 'not-a-theme']));
        Settings::flush();
        assert_true(Settings::get('website', 'site_theme') !== 'not-a-theme', 'unknown themes are refused');

        dispatch(fake_request('POST', '/admin/settings/website', ['_tab' => 'theme', 'site_theme' => 'industrial-india', '_apply_preset' => '1', 'legal_name' => 'Example Industries Private Limited']));
        Settings::flush();
        assert_same('industrial-india', Settings::get('website', 'site_theme'));
        assert_same('Inter Tight', Settings::get('website', 'heading_font'));
        assert_same('#1B3A6B', Settings::get('website', 'color_primary'));

        $page = dispatch(fake_request('GET', $themePage()));
        assert_same(200, $page->status);
        assert_contains('css/themes/industrial-india.css', $page->body);
        assert_contains('data-site-theme="industrial-india"', $page->body);
        assert_contains('font-family:"Inter Tight"', $page->body, 'the theme font is loaded (from this site: a local copy exists)');
        assert_contains('"legalName":"Example Industries Private Limited"', $page->body);
        // Applying a theme lets the footer follow the theme's secondary colour.
        assert_same('', Settings::get('footer', 'background'));
        assert_not_contains('--footer-bg:', $page->body);

        // Choosing another theme without the preset keeps the brand values.
        dispatch(fake_request('POST', '/admin/settings/website', ['_tab' => 'theme', 'site_theme' => 'tech-shypl']));
        Settings::flush();
        assert_same('tech-shypl', Settings::get('website', 'site_theme'));
        assert_same('Inter Tight', Settings::get('website', 'heading_font'));

        dispatch(fake_request('POST', '/admin/settings/website', ['_tab' => 'theme', 'site_theme' => 'default']));
        Settings::flush();
        assert_not_contains('css/themes/', dispatch(fake_request('GET', $themePage()))->body, 'the original look has no layer');
    });
});

test('the admin takes the site\'s accent colour', function () use ($keepSettings): void {
    $keepSettings(function (): void {
        sign_in_as('super-admin');
        assert_not_contains('--brand-grad:linear-gradient(135deg, #0f7c7a', dispatch(fake_request('GET', '/admin'))->body);
        Settings::save('website', ['admin_accent' => '#0f7c7a'], true);
        assert_contains('--brand-grad:linear-gradient(135deg, #0f7c7a', dispatch(fake_request('GET', '/admin'))->body);
    });
});

test('the showcase theme keeps the site\'s colours and fonts and loads its motion scripts in order', function () use ($keepSettings, $themePage): void {
    $keepSettings(function () use ($themePage): void {
        sign_in_as('super-admin');
        Settings::save('website', ['color_primary' => '#123456', 'heading_font' => 'Sora'], true);
        dispatch(fake_request('POST', '/admin/settings/website', ['_tab' => 'theme', 'site_theme' => 'showcase', '_apply_preset' => '1', 'smooth_scroll' => '1']));
        Settings::flush();
        assert_same('showcase', Settings::get('website', 'site_theme'));
        assert_same('#123456', Settings::get('website', 'color_primary'), 'the preset leaves colours alone');
        assert_same('Sora', Settings::get('website', 'heading_font'), 'the preset leaves fonts alone');
        assert_same('999px', Settings::get('website', 'button_radius'), 'the preset sets corners');

        $body = dispatch(fake_request('GET', $themePage()))->body;
        assert_contains('css/themes/showcase.css', $body);
        assert_contains('vendor/lenis.css', $body);
        assert_contains("classList.add('has-motion')", $body, 'content is hidden for the entrance only when motion will run');
        assert_contains("matchMedia('(prefers-reduced-motion: reduce)')", $body);
        assert_contains('data-smooth-scroll', $body);
        $order = array_map(static fn (string $f) => strpos($body, $f), ['vendor/gsap.min.js', 'vendor/ScrollTrigger.min.js', 'vendor/lenis.min.js', 'js/showcase.js', 'js/site.js']);
        assert_true(!in_array(false, $order, true), 'every script is on the page');
        $sorted = $order;
        sort($sorted);
        assert_same($sorted, $order, 'GSAP, ScrollTrigger and Lenis load before showcase.js, and showcase.js before site.js');
        assert_true((bool) preg_match('~<script nonce="[^"]+" src="/assets/vendor/gsap\.min\.js\?v=\w+" defer></script>~', $body), 'scripts carry the CSP nonce and are deferred');

        // Other themes add no scripts.
        dispatch(fake_request('POST', '/admin/settings/website', ['_tab' => 'theme', 'site_theme' => 'tech-shypl']));
        Settings::flush();
        $body = dispatch(fake_request('GET', $themePage()))->body;
        assert_not_contains('vendor/gsap.min.js', $body);
        assert_not_contains('has-motion', $body);
    });
});
