<?php

declare(strict_types=1);

use App\Builder\Elements;
use App\Builder\Layout;
use App\Builder\Renderer;
use App\Core\DB;
use App\Services\Settings;

/** Render one widget the way the site (or the editor) does. */
$render = static function (string $type, array $settings, bool $editor = false): string {
    $layout = Layout::normalize(['elements' => [['type' => 'container', 'children' => [['type' => $type, 'settings' => $settings]]]]]);
    return Renderer::render($layout, ['editor' => $editor])['html'];
};

/** Run $fn, then restore the modules and product settings. */
$keep = static function (callable $fn): void {
    $saved = [];
    foreach (['modules', 'product'] as $g) {
        $saved[$g] = DB::value('SELECT data FROM settings WHERE `group` = ?', [$g]);
    }
    try {
        $fn();
    } finally {
        foreach ($saved as $g => $data) {
            if ($data === null || $data === false) {
                DB::query('DELETE FROM settings WHERE `group` = ?', [$g]);
            } else {
                DB::query('UPDATE settings SET data = ? WHERE `group` = ?', [$data, $g]);
            }
        }
        Settings::flush();
    }
};

$tag = static fn (): string => bin2hex(random_bytes(3));

$manufacturingTypes = static fn (): array => array_keys(array_filter(Elements::all(), static fn ($d) => $d['category'] === 'manufacturing'));

test('there are twelve manufacturing widgets and each renders in the editor without errors', function () use ($render, $manufacturingTypes): void {
    $types = $manufacturingTypes();
    assert_same(12, count($types));
    foreach ($types as $type) {
        assert_true(is_file(BASE_PATH . '/views/builder/widgets/' . $type . '.php'), $type . ' has a template');
        $html = $render($type, [], true);
        assert_not_contains('could not be shown', $html, $type . ' renders');
        assert_contains('data-el-type="' . $type . '"', $html, $type . ' is selectable in the editor');
    }
});

test('with nothing verified to show, manufacturing widgets leave no trace on the site', function () use ($render, $manufacturingTypes): void {
    foreach ($manufacturingTypes() as $type) {
        if ($type === 'video_hero') {
            continue; // has a default heading
        }
        $html = $render($type, ['items' => [999999999], 'products' => [999999999], 'capability' => [999999999]]);
        assert_not_contains('bx-w-' . $type, $html, $type . ' is dropped when empty');
    }
});

test('the facility showcase shows verified, published facilities only', function () use ($render, $tag): void {
    $t = $tag();
    $ok = DB::insert('manufacturing_units', ['name' => 'Verified unit ' . $t, 'slug' => 'vu-' . $t, 'legal_entity' => 'Example Industries Private Limited', 'city' => 'Pune',
        'built_up_area' => '12500.00', 'area_unit' => 'SQFT', 'processes' => json_encode(['Stamping']), 'status' => 'PUBLISHED', 'verified' => 1]);
    $no = DB::insert('manufacturing_units', ['name' => 'Unverified unit ' . $t, 'slug' => 'uu-' . $t, 'status' => 'PUBLISHED', 'verified' => 0]);
    $html = $render('facility_showcase', ['items' => [$ok, $no], 'heading' => 'Plants']);
    assert_contains('Verified unit ' . $t, $html);
    assert_contains('12,500 sq ft', $html);
    assert_contains('Example Industries Private Limited', $html);
    assert_contains('Stamping', $html);
    assert_not_contains('Unverified unit ' . $t, $html);
});

test('joint-venture shares appear only when they add up to exactly 100% with a source', function () use ($render): void {
    $holders = [['name' => 'Alpha Private Limited', 'country' => 'India', 'percent' => '50.5'], ['name' => 'Beta Co., Ltd.', 'country' => 'Taiwan', 'percent' => '49.5']];
    $html = $render('jv_ownership', ['holders' => $holders, 'source' => 'Shareholders\' agreement', 'company' => 'Alpha Beta JV Private Limited']);
    assert_contains('50.5%', $html);
    assert_contains('49.5%', $html);
    assert_contains('Source: ' . e("Shareholders' agreement"), $html);

    $holders[1]['percent'] = '49';
    assert_not_contains('mfg-jv', $render('jv_ownership', ['holders' => $holders, 'source' => 'x']), 'a total of 99.5% is not shown');
    assert_contains('99.50%', $render('jv_ownership', ['holders' => $holders, 'source' => 'x'], true), 'the editor says why');
    $holders[1]['percent'] = '49.5';
    assert_not_contains('mfg-jv', $render('jv_ownership', ['holders' => $holders, 'source' => '']), 'a source is required');
});

test('figures without a source are held back', function () use ($render): void {
    $stats = [['value' => '1,20,000', 'suffix' => '+', 'label' => 'Parts a month', 'source' => 'Plant records, 2025'], ['value' => '45', 'suffix' => '', 'label' => 'Presses', 'source' => '']];
    $html = $render('industrial_stats', ['stats' => $stats]);
    assert_contains('1,20,000', $html);
    assert_contains('data-count-to="120000"', $html);
    assert_contains('Plant records, 2025', $html);
    assert_not_contains('Presses', $html);
    assert_contains('Presses needs a source', $render('industrial_stats', ['stats' => $stats], true));
});

test('expired certificates and future capabilities stay where they belong', function () use ($render, $tag): void {
    $t = $tag();
    $valid = DB::insert('certifications', ['name' => 'IATF ' . $t, 'slug' => 'iatf-' . $t, 'holder_entity' => 'Example Industries Private Limited', 'valid_until' => '2099-01-01', 'status' => 'PUBLISHED', 'verified' => 1]);
    $old = DB::insert('certifications', ['name' => 'Old ISO ' . $t, 'slug' => 'old-' . $t, 'holder_entity' => 'Example Industries Private Limited', 'valid_until' => '2020-01-01', 'status' => 'PUBLISHED', 'verified' => 1]);
    $html = $render('certification_showcase', ['items' => [$valid, $old]]);
    assert_contains('IATF ' . $t, $html);
    assert_contains('Held by', $html);
    assert_not_contains('Old ISO ' . $t, $html);

    $now = DB::insert('capabilities', ['name' => 'Welding ' . $t, 'slug' => 'weld-' . $t, 'lifecycle' => 'CURRENT', 'status' => 'PUBLISHED',
        'process_steps' => json_encode([['title' => 'Fixture', 'text' => 'Parts are clamped']])]);
    $later = DB::insert('capabilities', ['name' => 'EV packs ' . $t, 'slug' => 'ev-' . $t, 'lifecycle' => 'FUTURE', 'status' => 'PUBLISHED']);
    $current = $render('capabilities_explorer', ['items' => [$now, $later], 'lifecycle' => 'CURRENT']);
    assert_contains('Welding ' . $t, $current);
    assert_contains('Parts are clamped', $current);
    assert_contains('data-mfg-tabs', $current);
    assert_not_contains('EV packs ' . $t, $current);
    $future = $render('capabilities_explorer', ['items' => [$now, $later], 'lifecycle' => 'FUTURE', 'future_label' => 'Planned']);
    assert_contains('EV packs ' . $t, $future);
    assert_contains('Planned', $future);
    assert_not_contains('Welding ' . $t, $future);

    $steps = $render('process_timeline', ['capability' => [$now]]);
    assert_contains('Fixture', $steps);
    assert_not_contains('has-photos', $steps);
    $pictured = $render('process_timeline', ['steps' => [
        ['title' => 'Printing', 'text' => '', 'image' => '/assets/img/step.jpg', 'alt' => 'Ink on a sheet'],
        ['title' => 'Drying', 'text' => ''],
    ]]);
    assert_contains('has-photos', $pictured);
    assert_contains('alt="Ink on a sheet"', $pictured);
    assert_same(1, substr_count($pictured, '<figure>'), 'a step without a photo has no empty frame');
});

test('product showcase keeps current and future products apart; showcase mode hides every price', function () use ($render, $keep, $tag): void {
    $keep(function () use ($render, $tag): void {
        $t = $tag();
        $india = (int) DB::value("SELECT id FROM countries WHERE code = 'IN'");
        $ids = [];
        foreach (['CURRENT' => 'Axle ' . $t, 'FUTURE' => 'Battery tray ' . $t] as $life => $name) {
            $id = DB::insert('products', ['name' => $name, 'slug' => 'p-' . strtolower($life) . '-' . $t, 'status' => 'PUBLISHED', 'published_at' => now(), 'currency' => 'INR',
                'annual_price' => '4321.00', 'lifecycle' => $life, 'specs' => json_encode([['label' => 'Material', 'value' => $life === 'CURRENT' ? 'Steel' : 'Aluminium']])]);
            DB::insert('product_countries', ['product_id' => $id, 'country_id' => $india, 'status' => 'PUBLISHED', 'published_at' => now(), 'currency' => 'INR', 'annual_price' => '4321.00']);
            $ids[$life] = $id;
        }
        $current = $render('product_showcase_grid', ['products' => array_values($ids), 'lifecycle' => 'CURRENT']);
        assert_contains('Axle ' . $t, $current);
        assert_not_contains('Battery tray ' . $t, $current);
        $future = $render('product_showcase_grid', ['products' => array_values($ids), 'lifecycle' => 'FUTURE', 'future_label' => 'In development']);
        assert_contains('Battery tray ' . $t, $future);
        assert_contains('In development', $future);
        assert_not_contains('4,321', $current . $future, 'the showcase never prices products');

        $compare = $render('product_comparison', ['products' => array_values($ids)]);
        assert_contains('Steel', $compare);
        assert_contains('Aluminium', $compare);

        $page = '/products/p-current-' . $t;
        assert_contains('4,321', dispatch(fake_request('GET', $page))->body, 'prices show normally');
        Settings::save('product', ['showcase_mode' => true], true);
        Settings::flush();
        $body = dispatch(fake_request('GET', $page))->body;
        assert_not_contains('4,321', $body, 'showcase mode hides the price');
        assert_not_contains('"priceCurrency"', $body, 'and the price in structured data');
        assert_contains('In development', dispatch(fake_request('GET', '/products/p-future-' . $t))->body);
    });
});

test('switching the Manufacturing module off hides its widgets from the editor and the site', function () use ($render, $keep, $tag): void {
    $keep(function () use ($render, $tag): void {
        $t = $tag();
        $id = DB::insert('milestones', ['slug' => 'ms-' . $t, 'year' => 1999, 'title' => 'Founded ' . $t, 'status' => 'PUBLISHED', 'verified' => 1]);
        assert_contains('Founded ' . $t, $render('company_timeline', ['items' => [$id]]));
        assert_true(isset(Elements::forEditor()['company_timeline']));

        Settings::save('modules', ['manufacturing' => false], true);
        Settings::flush();
        assert_not_contains('Founded ' . $t, $render('company_timeline', ['items' => [$id]]));
        assert_false(isset(Elements::forEditor()['company_timeline']));
        sign_in_as('super-admin');
        assert_same(404, dispatch(fake_request('GET', '/admin/manufacturing'))->status);
    });
});

test('the builder editor offers manufacturing records to pick', function () use ($tag): void {
    $t = $tag();
    DB::insert('technology_partners', ['name' => 'Partner ' . $t, 'slug' => 'partner-' . $t, 'status' => 'DRAFT', 'verified' => 0]);
    $page = DB::insert('pages', ['country_id' => (int) DB::value("SELECT id FROM countries WHERE code = 'IN'"), 'title' => 'Mfg picker', 'slug' => 'mfg-picker-' . $t, 'status' => 'DRAFT']);
    sign_in_as('content-marketing');
    $body = dispatch(fake_request('GET', '/admin/builder/page/' . $page))->body;
    assert_contains('mfg_partners', $body);
    assert_contains('Partner ' . $t . ' (draft, not verified)', $body);
});

test('a section whose widgets have nothing to show leaves nothing on the site', function (): void {
    DB::query("UPDATE certifications SET status = 'DRAFT' WHERE deleted_at IS NULL"); // no published certificate
    $layout = Layout::normalize(['elements' => [
        ['type' => 'container', 'children' => [['type' => 'certification_showcase', 'settings' => ['heading' => 'Certificates']]]],
        ['type' => 'container', 'settings' => ['min_height' => ['size' => 40, 'unit' => 'px']], 'children' => []],
    ]]);
    $site = Renderer::render($layout, ['editor' => false])['html'];
    assert_same(1, substr_count($site, 'bx-con '), 'only the container that was left empty on purpose remains');
    assert_not_contains('Certificates', $site);
    $editor = Renderer::render($layout, ['editor' => true])['html'];
    assert_same(2, substr_count($editor, 'bx-con '), 'the editor still shows both, so the section can be edited');
});

test('a capability panel shows its photo (or its icon) and each description line as a point', function () use ($render, $tag): void {
    $t = $tag();
    $media = DB::insert('media', ['filename' => "cap-$t.jpg", 'storage_key' => "test/cap-$t.jpg", 'url' => "/uploads/test/cap-$t.jpg",
        'mime_type' => 'image/jpeg', 'size' => 100, 'width' => 800, 'height' => 600, 'alt_text' => 'Etched grill ' . $t]);
    $photo = DB::insert('capabilities', ['name' => 'Etching ' . $t, 'slug' => 'etch-' . $t, 'lifecycle' => 'CURRENT', 'status' => 'PUBLISHED', 'image_id' => $media,
        'icon' => 'grid', 'description' => "Fine holes in steel.\n\nTechnology partner: <b>Example</b>, Japan."]);
    $icon = DB::insert('capabilities', ['name' => 'Flock ' . $t, 'slug' => 'flock-' . $t, 'lifecycle' => 'CURRENT', 'status' => 'PUBLISHED',
        'icon' => 'layers', 'description' => 'One line only.']);
    $html = $render('capabilities_explorer', ['items' => [$photo, $icon], 'lifecycle' => 'CURRENT']);
    assert_contains('alt="Etched grill ' . $t . '"', $html, 'the photo with its alt text');
    assert_contains('<ul class="mfg-points"><li>Fine holes in steel.</li><li>Technology partner: &lt;b&gt;Example&lt;/b&gt;, Japan.</li></ul>', $html, 'blank lines dropped, text escaped');
    assert_contains('mfg-panel-media is-icon', $html, 'no photo: the icon instead, never a stand-in photo');
    assert_contains('<div class="mfg-text">One line only.</div>', $html, 'a single line stays a paragraph');
});

test('connecting lines appear only where the explorer has them switched on', function () use ($render, $tag): void {
    $t = $tag();
    $id = DB::insert('capabilities', ['name' => 'Lines ' . $t, 'slug' => 'lines-' . $t, 'lifecycle' => 'CURRENT', 'status' => 'PUBLISHED']);
    $off = $render('capabilities_explorer', ['items' => [$id], 'nav_style' => 'list']);
    $on = $render('capabilities_explorer', ['items' => [$id], 'nav_style' => 'list', 'links' => true]);
    $buttons = $render('capabilities_explorer', ['items' => [$id], 'nav_style' => 'buttons', 'links' => true]);
    assert_not_contains('is-linked', $off, 'off by default');
    assert_contains('mfg-explorer is-list is-linked', $on);
    assert_not_contains('is-linked', $buttons, 'only with the large list');
});
