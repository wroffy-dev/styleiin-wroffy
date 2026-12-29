<?php

declare(strict_types=1);

use App\Core\DB;
use App\Core\Request;

/*
 * The site packages in deploy/site-packages build and import cleanly: every
 * section survives the import, manufacturing records arrive unverified, and the
 * forms are usable.
 */

$build = static function (string $name): string {
    $zip = sys_get_temp_dir() . '/pkg-' . $name . '-' . bin2hex(random_bytes(3)) . '.zip';
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/deploy/site-packages/build.php') . ' ' . escapeshellarg($name) . ' ' . escapeshellarg($zip) . ' 2>&1';
    exec($cmd, $out, $code);
    assert_same(0, $code, implode("\n", $out));
    return $zip;
};

/** Number of elements in a layout tree. */
$count = static function (array $elements) use (&$count): int {
    $n = 0;
    foreach ($elements as $el) {
        $n += 1 + $count($el['children'] ?? []);
    }
    return $n;
};

test('the Styleiin Group package builds and imports as drafts with every section intact', function () use ($build, $count): void {
    $zip = $build('styleiingroup.com');
    $archive = new ZipArchive();
    $archive->open($zip);
    $manifest = json_decode((string) $archive->getFromName('manifest.json'), true);
    $layouts = [];
    foreach ($manifest['pages'] as $p) {
        $layouts[$p['slug']] = json_decode((string) $archive->getFromName($p['file']), true)['layout']['elements'];
    }
    $archive->close();
    assert_same(8, count($manifest['pages']));

    sign_in_as('super-admin');
    $req = fake_request('POST', '/admin/site-import', ['existing' => 'draft', 'templates' => '1', 'menus' => '1', 'redirects' => '1']);
    $res = dispatch(new Request('POST', $req->path, [], $req->body, ['package' => ['name' => 'site.zip', 'type' => 'application/zip', 'tmp_name' => $zip, 'size' => filesize($zip), 'error' => UPLOAD_ERR_OK]], $req->server, []));
    unlink($zip);
    assert_same(200, $res->status, substr($res->body, 0, 300));
    assert_not_contains('was not imported', $res->body);

    foreach ($layouts as $slug => $elements) {
        $page = DB::first("SELECT * FROM pages WHERE slug = ? AND deleted_at IS NULL", [$slug]);
        assert_true($page !== null, "page /$slug");
        $stored = json_decode((string) ($page['builder_draft'] ?: $page['builder_layout']), true)['elements'];
        assert_same($count($elements), $count($stored), "/$slug keeps every section");
        if ($slug !== '') {
            assert_same('DRAFT', $page['status'], "/$slug is a draft until reviewed");
        }
    }

    assert_same(4, (int) DB::value("SELECT COUNT(*) FROM manufacturing_units WHERE legal_entity IN ('Styleiin India Private Limited', 'Styleiin Hon Yu Private Limited') AND deleted_at IS NULL"));
    assert_same(0, (int) DB::value("SELECT COUNT(*) FROM manufacturing_units WHERE (verified = 1 OR status = 'PUBLISHED') AND code IN ('SI-U1', 'SI-U2', 'SI-U3', 'SHYPL-1')"));
    // Unit 1 figures as the client confirmed them (17 Dec 2026); SHYPL's share of Ghiloth is still open.
    assert_same(['39506.00', 175], [DB::value("SELECT site_area FROM manufacturing_units WHERE code = 'SI-U1'"), (int) DB::value("SELECT workforce FROM manufacturing_units WHERE code = 'SI-U1'")]);
    assert_same(null, DB::value("SELECT site_area FROM manufacturing_units WHERE code = 'SHYPL-1'"), 'SHYPL figures at Ghiloth are not in the package');
    // Only the certificates the client sent: all held by Styleiin India, imported unverified as drafts.
    $sent = DB::all("SELECT * FROM certifications WHERE name IN ('IATF 16949:2016', 'ISO 9001:2015', 'ISO 14001:2015') AND deleted_at IS NULL");
    assert_same(3, count($sent));
    foreach ($sent as $c) {
        assert_same(['Styleiin India Private Limited', 0, 'DRAFT', null], [$c['holder_entity'], (int) $c['verified'], $c['status'], $c['certificate_no']], "{$c['name']} stays an unverified draft under the holder named on it");
    }

    $form = (int) DB::value("SELECT id FROM forms WHERE slug = 'group-enquiry'");
    assert_true($form > 0);
    assert_same(0, (int) DB::value('SELECT COUNT(*) FROM form_fields WHERE form_id = ? AND show_label = 0 AND (placeholder IS NULL OR placeholder = \'\')', [$form]), 'every field has visible text');
});

test('the Styleiin India package builds and imports with only its own facilities and no invented content', function () use ($build, $count): void {
    $zip = $build('styleiin.com');
    $archive = new ZipArchive();
    $archive->open($zip);
    $manifest = json_decode((string) $archive->getFromName('manifest.json'), true);
    $layouts = [];
    foreach ($manifest['pages'] as $p) {
        $raw = (string) $archive->getFromName($p['file']);
        assert_not_contains('Why teams choose', $raw, "/{$p['slug']} has no default block heading");
        assert_true(!preg_match('/ghiloth|rajasthan|kotputli|301705/i', $raw), "/{$p['slug']} names no Rajasthan location (client, 17 Dec 2026)");
        assert_true(!preg_match('/\b\d{3}[A-Z]\d[A-Z]\d{2}|\bPPM\b|\bY[A-Z\d]{2}\b/', $raw), "/{$p['slug']} carries no customer part numbers, model codes or quality-level claims");
        $layouts[$p['slug']] = json_decode($raw, true)['layout']['elements'];
    }
    $archive->close();
    assert_same(11, count($manifest['pages']));
    assert_true(array_key_exists('quality-certifications', $layouts), 'the quality and certifications page is in the package');
    assert_true(array_key_exists('products', $layouts), 'the catalogue landing page is in the package');

    // Only Styleiin India's Delhi units: the Ghiloth (Rajasthan) unit is not on this site, and SHYPL's
    // facility stays on the SHYPL site.
    $facilities = $manifest['manufacturing']['facilities'];
    assert_same(['SI-U2', 'SI-U3'], array_column($facilities, 'code'));
    assert_same(['Unit 1, Kirti Nagar', 'Unit 2, Narela'], array_column($facilities, 'name'));
    assert_same(['Screen printing', 'Vacuum forming'], $facilities[1]['processes']);
    assert_same(['Delhi'], array_values(array_unique(array_column($facilities, 'state'))));
    assert_same(['Styleiin India Private Limited'], array_values(array_unique(array_column($facilities, 'legal_entity'))));
    foreach ($manifest['manufacturing']['certifications'] as $c) {
        assert_true(!preg_match('/ghiloth|rajasthan/i', (string) $c['scope']) && empty($c['image']), "{$c['name']} shows no Rajasthan address");
    }
    // Joint-venture shares exactly as given, and no future products among current capabilities.
    $jv = array_values(array_filter($manifest['manufacturing']['milestones'], fn ($m) => str_contains($m['title'], 'SHYPL')))[0]['description'];
    assert_contains('55%', $jv);
    assert_contains('45%', $jv);
    assert_same(['CURRENT'], array_values(array_unique(array_column($manifest['manufacturing']['capabilities'], 'lifecycle'))));

    sign_in_as('super-admin');
    $req = fake_request('POST', '/admin/site-import', ['existing' => 'draft', 'templates' => '1', 'menus' => '1', 'redirects' => '1']);
    $res = dispatch(new Request('POST', $req->path, [], $req->body, ['package' => ['name' => 'site.zip', 'type' => 'application/zip', 'tmp_name' => $zip, 'size' => filesize($zip), 'error' => UPLOAD_ERR_OK]], $req->server, []));
    unlink($zip);
    assert_same(200, $res->status, substr($res->body, 0, 300));
    assert_not_contains('was not imported', $res->body);

    foreach ($layouts as $slug => $elements) {
        $page = DB::first("SELECT * FROM pages WHERE slug = ? AND deleted_at IS NULL", [$slug]);
        assert_true($page !== null, "page /$slug");
        $stored = json_decode((string) ($page['builder_draft'] ?: $page['builder_layout']), true)['elements'];
        assert_same($count($elements), $count($stored), "/$slug keeps every section");
    }

    assert_same(0, (int) DB::value("SELECT COUNT(*) FROM manufacturing_units WHERE (verified = 1 OR status = 'PUBLISHED') AND code IN ('SI-U1', 'SI-U2', 'SI-U3')"));
    // Only the certificates the client sent: all held by Styleiin India, imported unverified as drafts.
    $sent = DB::all("SELECT * FROM certifications WHERE name IN ('IATF 16949:2016', 'ISO 9001:2015', 'ISO 14001:2015') AND deleted_at IS NULL");
    assert_same(3, count($sent));
    foreach ($sent as $c) {
        assert_same(['Styleiin India Private Limited', 0, 'DRAFT', null], [$c['holder_entity'], (int) $c['verified'], $c['status'], $c['certificate_no']], "{$c['name']} stays an unverified draft under the holder named on it");
    }
    $form = (int) DB::value("SELECT id FROM forms WHERE slug = 'enquiry'");
    assert_true($form > 0);
    assert_same(0, (int) DB::value('SELECT COUNT(*) FROM form_fields WHERE form_id = ? AND show_label = 0 AND (placeholder IS NULL OR placeholder = \'\')', [$form]), 'every field has visible text');

    // The bare product base may hold a page; addresses below it still belong to products.
    $products = DB::first("SELECT id, country_id FROM pages WHERE slug = 'products' AND deleted_at IS NULL");
    App\Services\Slugs::assertPageSlug('products', (int) $products['country_id'], (int) $products['id']);
    assert_throws(App\Core\ValidationException::class, fn () => App\Services\Slugs::assertPageSlug('products/door-sill', (int) $products['country_id']));
});

test('the SHYPL package builds and imports with its own facility, exact shares and no unverified claims', function () use ($build, $count): void {
    $zip = $build('shypl.in');
    $archive = new ZipArchive();
    $archive->open($zip);
    $manifest = json_decode((string) $archive->getFromName('manifest.json'), true);
    $layouts = [];
    $strings = [];
    $walk = static function (mixed $v) use (&$walk, &$strings): void {
        if (is_string($v)) {
            $strings[] = $v;
        } elseif (is_array($v)) {
            array_walk($v, $walk);
        }
    };
    foreach ($manifest['pages'] as $p) {
        $raw = (string) $archive->getFromName($p['file']);
        assert_not_contains('Why teams choose', $raw, "/{$p['slug']} has no default block heading");
        $layouts[$p['slug']] = json_decode($raw, true)['layout']['elements'];
        if ($p['slug'] !== 'products') {
            $walk($layouts[$p['slug']]);
        }
    }
    $archive->close();
    $walk($manifest['manufacturing']);

    // The nine pages the brief asks for.
    assert_same(['', 'about', 'joint-venture', 'solutions', 'products', 'capabilities', 'manufacturing-facility', 'quality-certifications', 'contact'], array_keys($layouts));

    // Vehicle names from the company profile only on the Products page (client's request of 28 Dec 2026).
    foreach ($strings as $s) {
        assert_same(0, preg_match('/\b(toyota|honda|maruti|suzuki|swift|dzire|vitara|sienta|altis|rav-?4|nissan|ariya|corolla)\b/i', $s), 'no customer or vehicle names: ' . $s);
        // Certificates are named only inside a placeholder until the client verifies them.
        if (preg_match('/ISO \d{4,5}|IATF/', $s)) {
            assert_contains('[To be confirmed', $s, 'certificates only inside a placeholder');
        }
    }
    assert_true(empty($manifest['manufacturing']['certifications']), 'no certificate records in the package');

    // Only SHYPL's own facility, without the disputed Ghiloth figures.
    $facilities = $manifest['manufacturing']['facilities'];
    assert_same(['SHYPL-1'], array_column($facilities, 'code'));
    assert_same('Styleiin Hon Yu Private Limited', $facilities[0]['legal_entity']);
    assert_true(empty($facilities[0]['site_area']) && empty($facilities[0]['workforce']), 'the disputed Ghiloth figures are not in the package');

    // Joint-venture shares exactly as given, adding up to 100.
    $jv = null;
    $find = static function (array $els) use (&$find, &$jv): void {
        foreach ($els as $el) {
            if (($el['type'] ?? '') === 'jv_ownership') {
                $jv = $el['settings'];
            }
            $find($el['children'] ?? []);
        }
    };
    $find($layouts['joint-venture']);
    assert_true($jv !== null, 'the joint venture page shows the shareholding');
    assert_same(['Styleiin India Private Limited' => '55', 'Hon Yu Auto Parts Co., Ltd.' => '45'], array_column($jv['holders'], 'percent', 'name'));
    $established = array_values(array_filter($manifest['manufacturing']['milestones'], fn ($m) => $m['year'] === 2026))[0]['description'];
    assert_contains('1 April 2026', $established);
    assert_contains('55%', $established);
    assert_contains('45%', $established);

    // The capabilities from Deck B, all current. The areas "Ambient Lighting Components" and "Metal Forming"
    // (slide 3) are the same work as the processes "Ambient Light Assembly" and "Press Forming" (slide 6): one entry each.
    assert_same(8, count($manifest['manufacturing']['capabilities']));
    assert_same(['CURRENT'], array_values(array_unique(array_column($manifest['manufacturing']['capabilities'], 'lifecycle'))));
    foreach (['Ambient Light Assembly', 'Press Forming', 'Chemical Etching', 'Laser Peeling', 'Precision Decorative Components', 'Injection Molding', 'Screen Printing', 'Wire Harness Assembly'] as $name) {
        assert_true(in_array($name, array_column($manifest['manufacturing']['capabilities'], 'name'), true), "capability $name");
    }

    sign_in_as('super-admin');
    $req = fake_request('POST', '/admin/site-import', ['existing' => 'draft', 'templates' => '1', 'menus' => '1', 'redirects' => '1']);
    $res = dispatch(new Request('POST', $req->path, [], $req->body, ['package' => ['name' => 'site.zip', 'type' => 'application/zip', 'tmp_name' => $zip, 'size' => filesize($zip), 'error' => UPLOAD_ERR_OK]], $req->server, []));
    unlink($zip);
    assert_same(200, $res->status, substr($res->body, 0, 300));
    assert_not_contains('was not imported', $res->body);

    foreach ($layouts as $slug => $elements) {
        $page = DB::first("SELECT * FROM pages WHERE slug = ? AND deleted_at IS NULL", [$slug]);
        assert_true($page !== null, "page /$slug");
        $stored = json_decode((string) ($page['builder_draft'] ?: $page['builder_layout']), true)['elements'];
        assert_same($count($elements), $count($stored), "/$slug keeps every section");
    }
    assert_same(0, (int) DB::value("SELECT COUNT(*) FROM manufacturing_units WHERE (verified = 1 OR status = 'PUBLISHED') AND code = 'SHYPL-1'"));
    // The SHYPL package carries no certificates: those the client sent are held by Styleiin India.
    assert_same(0, (int) DB::value("SELECT COUNT(*) FROM certifications WHERE holder_entity LIKE 'Styleiin Hon Yu%'"), 'no certificate under SHYPL');
    $form = (int) DB::value("SELECT id FROM forms WHERE slug = 'enquiry'");
    assert_same(0, (int) DB::value('SELECT COUNT(*) FROM form_fields WHERE form_id = ? AND show_label = 0 AND (placeholder IS NULL OR placeholder = \'\')', [$form]), 'every field has visible text');
});

test('the product galleries use only optimised, captioned photos of each company\'s own parts', function () use ($build): void {
    $expect = ['styleiin.com' => ['india-', 62, ['Hydrographic printing', '3D stick-on', 'Vacuum formed', 'Flocking', 'Speaker grills', 'Door sill guards', 'Ambient light', 'Window garnish', 'Spare wheel cover']], 'shypl.in' => ['shypl-', 37, ['Door lighting', 'Lighted sills and trunk', 'Touch light', 'Speaker grills', 'Door sill guards', 'Window garnish']]];
    foreach ($expect as $name => [$prefix, $images, $groups]) {
        $zip = $build($name);
        $archive = new ZipArchive();
        $archive->open($zip);
        $manifest = json_decode((string) $archive->getFromName('manifest.json'), true);
        $file = array_values(array_filter($manifest['pages'], fn ($p) => $p['slug'] === 'products'))[0]['file'];
        $gallery = null; // the page's galleries, taken together
        $find = static function (array $els) use (&$find, &$gallery): void {
            foreach ($els as $el) {
                if (($el['type'] ?? '') === 'automotive_gallery') {
                    // Publication rights are still open: every gallery says so.
                    assert_contains('[To be confirmed', $el['settings']['intro'], 'photo rights placeholder');
                    $gallery['images'] = array_merge($gallery['images'] ?? [], $el['settings']['images']);
                }
                $find($el['children'] ?? []);
            }
        };
        $find(json_decode((string) $archive->getFromName($file), true)['layout']['elements']);
        assert_true($gallery !== null, "$name: the products page has a photo gallery");
        assert_same($images, count($gallery['images']), "$name: gallery size");
        assert_same($groups, array_values(array_unique(array_column($gallery['images'], 'group'))), "$name: filter groups");
        foreach ($gallery['images'] as $img) {
            assert_same(1, preg_match('#^pkg:media/products/' . preg_quote($prefix, '#') . '[a-z0-9-]+\.jpg$#', $img['image']), "$name: only its own product photos ({$img['image']})");
            assert_true(trim($img['alt']) !== '' && trim($img['caption']) !== '', "$name: {$img['image']} has alt text and a caption");
            // Vehicle names from the company profiles are allowed (client's request of 28 Dec 2026); audio brands stay out.
            $names = 'mercedes|burmester|bowers|devialet|ford|damd|klc';
            assert_same(0, preg_match('/\b(' . $names . ')\b/i', $img['image'] . ' ' . $img['alt'] . ' ' . $img['caption']), "$name: no other brand names");
            $data = $archive->getFromName(substr($img['image'], 4));
            assert_true($data !== false, "$name: {$img['image']} is in the package");
            assert_true(strlen($data) <= 400 * 1024, "$name: {$img['image']} is at most 400 KB");
            $size = getimagesizefromstring($data);
            assert_same(IMAGETYPE_JPEG, $size[2], "$name: {$img['image']} is a JPEG");
            assert_true($size[0] <= 1200 && abs($size[0] * 3 - $size[1] * 4) <= 4, "$name: {$img['image']} is 4:3 and at most 1200 px wide");
        }
        $archive->close();
        unlink($zip);
    }
});

test('every package page has search titles and descriptions of a usable length, a share image and the right page types', function () use ($build): void {
    // Each site's title template adds " | <site name>".
    $sites = [
        'styleiingroup.com' => [' | Styleiin Group', null, ['about' => 'AboutPage', 'contact' => 'ContactPage']],
        'styleiin.com' => [' | Styleiin India', 'Styleiin India Private Limited', ['about' => 'AboutPage', 'products' => 'CollectionPage', 'contact' => 'ContactPage']],
        'shypl.in' => [' | SHYPL', 'Styleiin Hon Yu Private Limited', ['about' => 'AboutPage', 'products' => 'CollectionPage', 'contact' => 'ContactPage']],
    ];
    foreach ($sites as $name => [$suffix, $legal, $types]) {
        $zip = $build($name);
        $archive = new ZipArchive();
        $archive->open($zip);
        $manifest = json_decode((string) $archive->getFromName('manifest.json'), true);
        $titles = [];
        foreach ($manifest['pages'] as $p) {
            $title = mb_strlen($p['seo_title'] . $suffix);
            $desc = mb_strlen($p['seo_description']);
            assert_true($title >= 25 && $title <= 60, "$name /{$p['slug']}: title is $title characters");
            assert_true($desc >= 70 && $desc <= 160, "$name /{$p['slug']}: description is $desc characters");
            $titles[] = $p['seo_title'];
            assert_same($types[$p['slug']] ?? null, $p['schema_type'] ?? null, "$name /{$p['slug']}: page type");
            foreach (['og_image', 'twitter_image'] as $k) {
                if (isset($p[$k])) {
                    assert_true($archive->getFromName(substr($p[$k], 4)) !== false && trim((string) ($p[$k . '_alt'] ?? '')) !== '', "$name /{$p['slug']}: $k is in the package and has alt text");
                }
            }
        }
        assert_same(count($titles), count(array_unique($titles)), "$name: no two pages share a title");

        // Legal name exactly as registered; the Group has none of its own, so none is claimed.
        assert_same($legal, $manifest['settings']['website']['legal_name'] ?? null, "$name: legal name");
        $seo = $manifest['settings']['seo'];
        $share = $archive->getFromName(substr($seo['default_og_image'], 4));
        assert_true($share !== false, "$name: the default share image is in the package");
        $size = getimagesizefromstring($share);
        assert_same([1200, 630], [$size[0], $size[1]], "$name: share image size");
        assert_true(trim($seo['default_og_image_alt']) !== '', "$name: share image alt text");
        $d = mb_strlen($seo['default_description']);
        assert_true($d >= 70 && $d <= 160, "$name: default description is $d characters");
        $archive->close();
        unlink($zip);
    }
});

test('each package names its own site exactly, keeps the designed scrolling and uses Showcase with the official brand and logos', function () use ($build): void {
    // The official Styleiin colours (from the logo: charcoal #373435, red #FF0000; buttons use #E00000 for contrast) on all
    // three, and the same fonts and text sizes (client, 29 Dec 2026); each site carries its logo for light and dark backgrounds.
    $colours = ['color_primary' => '#E00000', 'color_secondary' => '#373435', 'color_accent1' => '#8C8889', 'color_accent2' => '#C9C6C7',
        'color_background' => '#FFFFFF', 'color_text' => '#373435', 'color_muted' => '#6B6768', 'color_border' => '#E3E1E2'];
    $sora = ['heading_font' => 'Sora', 'heading_weight' => '600', 'body_font' => 'Inter', 'body_weight' => '400', 'base_font_size' => '16px', 'body_line_height' => '1.6', 'heading_line_height' => '1.05'];
    $styleiin = ['logo_url' => 'pkg:media/brand/styleiin-logo.png', 'logo_dark_url' => 'pkg:media/brand/styleiin-logo-light.png'];
    $brands = [
        'styleiingroup.com' => $colours + $sora + $styleiin,
        'styleiin.com' => $colours + $sora + $styleiin,
        'shypl.in' => $colours + $sora + ['logo_url' => 'pkg:media/brand/styleiin-hyap-logo.png', 'logo_dark_url' => 'pkg:media/brand/styleiin-hyap-logo-light.png'],
    ];
    foreach (['styleiingroup.com' => 'Styleiin Group', 'styleiin.com' => 'Styleiin India', 'shypl.in' => 'SHYPL'] as $name => $site) {
        $zip = $build($name);
        $archive = new ZipArchive();
        $archive->open($zip);
        $website = json_decode((string) $archive->getFromName('manifest.json'), true)['settings']['website'];
        $archive->close();
        unlink($zip);
        assert_same($site, $website['site_name'], "$name: site name");
        assert_same(true, $website['smooth_scroll'], "$name: smooth scrolling");
        assert_same('showcase', $website['site_theme'] ?? null, "$name: Showcase theme");
        foreach ($brands[$name] as $key => $value) {
            assert_same($value, $website[$key] ?? null, "$name: $key is the official brand value");
        }
        assert_same([], array_diff(array_keys($website), array_merge(['site_name', 'legal_name', 'smooth_scroll', 'site_theme'], ['color_primary', 'color_secondary', 'color_accent1', 'color_accent2', 'color_background', 'color_text', 'color_muted', 'color_border', 'heading_font', 'heading_weight', 'body_font', 'body_weight', 'base_font_size', 'body_line_height', 'heading_line_height', 'logo_url', 'logo_dark_url'])), "$name: no contact details or other settings");
    }
});

test('every photo of a unit, capability or partner in the packages carries a written description', function () use ($build): void {
    foreach (['styleiingroup.com', 'styleiin.com', 'shypl.in'] as $name) {
        $archive = new ZipArchive();
        $archive->open($build($name));
        $manifest = json_decode((string) $archive->getFromName('manifest.json'), true);
        $archive->close();
        foreach ($manifest['manufacturing'] ?? [] as $type => $rows) {
            foreach ($rows as $row) {
                if (!empty($row['image'])) {
                    $what = "$name $type " . ($row['name'] ?? $row['title'] ?? '?');
                    assert_true(is_string($row['image_alt'] ?? null) && strlen($row['image_alt']) >= 20, "$what has a description");
                    $fromFile = ucfirst(str_replace(['-', '_'], ' ', pathinfo((string) $row['image'], PATHINFO_FILENAME)));
                    assert_true(strcasecmp($row['image_alt'], $fromFile) !== 0, "$what is not the file name");
                }
            }
        }
    }
});
