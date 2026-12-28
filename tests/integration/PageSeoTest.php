<?php

declare(strict_types=1);

use App\Core\DB;
use App\Core\Request;
use App\Services\Settings;

/*
 * Page SEO completeness (Phase 9): X/Twitter tags, og:image:alt, the page's own
 * schema.org type, and the site settings a package may set.
 */

$india = static fn (): int => (int) DB::value("SELECT id FROM countries WHERE code = 'IN'");
$media = static function (string $name, string $alt): array {
    $url = '/media/seo-test/' . $name . '-' . bin2hex(random_bytes(3)) . '.png';
    $id = DB::insert('media', ['filename' => basename($url), 'storage_key' => ltrim($url, '/'), 'url' => $url, 'provider' => 'local', 'mime_type' => 'image/png', 'kind' => 'IMAGE', 'size' => 68, 'alt_text' => $alt]);
    return [$id, $url];
};
/** The JSON-LD items of a page, by @type. */
$ld = static function (string $html): array {
    preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m);
    $out = [];
    foreach ($m[1] as $json) {
        $item = json_decode($json, true);
        $out[$item['@type'] ?? '?'] = $item;
    }
    return $out;
};

test('a page shows its X/Twitter tags, share image alt text and declared page type', function () use ($india, $media, $ld): void {
    [$ogId] = $media('share', 'Factory entrance at dusk');
    [$twId, $twUrl] = $media('x-card', 'Close-up of an etched grill');
    DB::insert('pages', ['country_id' => $india(), 'title' => 'SEO about', 'slug' => 'seo-about', 'status' => 'PUBLISHED', 'published_at' => now(),
        'seo_description' => 'Who we are and what we make, in a description long enough to be useful.',
        'og_image_id' => $ogId, 'twitter_title' => 'About us on X', 'twitter_description' => 'A shorter line for X.', 'twitter_image_id' => $twId, 'schema_type' => 'AboutPage']);
    $html = dispatch(fake_request('GET', '/seo-about'))->body;
    assert_contains('<meta property="og:image:alt" content="Factory entrance at dusk">', $html);
    assert_contains('<meta name="twitter:title" content="About us on X">', $html);
    assert_contains('<meta name="twitter:description" content="A shorter line for X.">', $html);
    assert_contains('<meta name="twitter:image" content="' . absolute_url($twUrl) . '">', $html);
    assert_contains('<meta name="twitter:image:alt" content="Close-up of an etched grill">', $html);
    $items = $ld($html);
    assert_true(isset($items['AboutPage']), 'the declared page type is in the structured data');
    assert_same(absolute_url('/#organization'), $items['AboutPage']['about']['@id']);
    assert_same(absolute_url('/#website'), $items['AboutPage']['isPartOf']['@id']);
    assert_same(absolute_url('/seo-about'), $items['AboutPage']['url']);
    assert_true(isset($items['BreadcrumbList']));

    // Nothing set: X falls back to the share fields, and the page is a plain WebPage.
    DB::insert('pages', ['country_id' => $india(), 'title' => 'SEO plain', 'slug' => 'seo-plain', 'status' => 'PUBLISHED', 'published_at' => now(), 'og_title' => 'Plain share title']);
    $html = dispatch(fake_request('GET', '/seo-plain'))->body;
    assert_contains('<meta name="twitter:title" content="Plain share title">', $html);
    $items = $ld($html);
    assert_true(isset($items['WebPage']) && !isset($items['AboutPage']), 'default page type');
    assert_true(!isset($items['WebPage']['about']), 'only the homepage and about pages are about the organisation');
});

test('the site search action is only claimed when the blog has something to search', function () use ($ld): void {
    $html = dispatch(fake_request('GET', '/seo-plain'))->body;
    $hasPosts = (bool) DB::value("SELECT 1 FROM blog_posts p JOIN countries c ON c.id = p.country_id AND c.code = 'IN' WHERE p.deleted_at IS NULL AND p.status = 'PUBLISHED' LIMIT 1");
    assert_same($hasPosts, isset($ld($html)['WebSite']['potentialAction']));
});

test('staff set the X fields and page type in the page editor; unknown types are refused', function () use ($india, $media): void {
    sign_in_as('admin');
    $id = DB::insert('pages', ['country_id' => $india(), 'title' => 'SEO edit', 'slug' => 'seo-edit', 'status' => 'DRAFT']);
    $edit = dispatch(fake_request('GET', '/admin/pages/' . $id))->body;
    // Both the settings form (hidden) and the SEO form carry the fields, so saving either keeps them.
    assert_true(substr_count($edit, 'name="twitter_title"') >= 2, 'twitter_title in both forms');
    assert_true(substr_count($edit, 'name="schema_type"') >= 2, 'schema_type in both forms');
    [, $twUrl] = $media('edit-card', 'Card');
    $base = ['title' => 'SEO edit', 'slug' => 'seo-edit', 'status' => 'DRAFT'];
    dispatch(fake_request('POST', '/admin/pages/' . $id, $base + ['twitter_title' => 'X title', 'twitter_description' => 'X text', 'twitter_image' => $twUrl, 'schema_type' => 'ContactPage']));
    $page = DB::first('SELECT * FROM pages WHERE id = ?', [$id]);
    assert_same(['X title', 'X text', 'ContactPage'], [$page['twitter_title'], $page['twitter_description'], $page['schema_type']]);
    assert_true((int) $page['twitter_image_id'] > 0, 'the X image is stored by its media id');

    dispatch(fake_request('POST', '/admin/pages/' . $id, $base + ['schema_type' => 'Product']));
    assert_same('ContactPage', DB::value('SELECT schema_type FROM pages WHERE id = ?', [$id]), 'a type outside the list is not saved');
});

test('a package sets the legal name and default share image only when it replaces the site', function () use ($ld): void {
    $keep = ['website' => DB::value("SELECT data FROM settings WHERE `group` = 'website'"), 'seo' => DB::value("SELECT data FROM settings WHERE `group` = 'seo'")];
    try {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
        $zipFor = static function () use ($png): string {
            $path = tempnam(sys_get_temp_dir(), 'pkg') . '.zip';
            $zip = new ZipArchive();
            $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            $zip->addFromString('manifest.json', (string) json_encode([
                'format' => 'site-package', 'version' => 1, 'name' => 'seo.example',
                'pages' => [['file' => 'pages/p.json', 'title' => 'Seo import', 'slug' => 'seo-import', 'schema_type' => 'CollectionPage',
                    'og_image' => 'pkg:media/share/seo-share.png', 'og_image_alt' => 'The plant gate', 'primary_keywords' => 'plant gate, etched parts']],
                'settings' => [
                    'website' => ['site_name' => 'Example Industries', 'legal_name' => 'Example Industries Private Limited', 'smooth_scroll' => true, 'contact_email' => 'not-allowed@example.com'],
                    'seo' => ['default_og_image' => 'pkg:media/share/seo-share.png', 'default_description' => 'Parts made in India.', 'noindex_site' => true],
                ],
            ]));
            $zip->addFromString('pages/p.json', (string) json_encode(['format' => 'builder-layout', 'version' => 1, 'kind' => 'page', 'name' => 'x',
                'layout' => ['version' => 1, 'elements' => [['type' => 'container', 'children' => [['type' => 'heading', 'settings' => ['title' => 'Seo import']]]]]]]));
            $zip->addFromString('media/share/seo-share.png', $png);
            $zip->close();
            return $path;
        };
        $send = static function (string $zip, array $body): App\Core\Response {
            $req = fake_request('POST', '/admin/site-import', $body + ['existing' => 'draft', 'templates' => '1', 'menus' => '1', 'redirects' => '1']);
            return dispatch(new Request('POST', $req->path, [], $req->body, ['package' => ['name' => 'site.zip', 'type' => 'application/zip', 'tmp_name' => $zip, 'size' => filesize($zip), 'error' => UPLOAD_ERR_OK]], $req->server, []));
        };
        sign_in_as('super-admin');
        $email = Settings::get('website', 'contact_email');

        // Without "replace" the settings stay as they are.
        $zip = $zipFor();
        $res = $send($zip, []);
        unlink($zip);
        assert_contains('only applied when the package replaces the site', $res->body);
        assert_true(Settings::get('website', 'legal_name') !== 'Example Industries Private Limited');
        assert_true(Settings::get('website', 'site_name') !== 'Example Industries');

        $zip = $zipFor();
        $res = $send($zip, ['replace' => '1']);
        unlink($zip);
        assert_same(200, $res->status, substr($res->body, 0, 300));
        Settings::flush();
        assert_same('Example Industries Private Limited', Settings::get('website', 'legal_name'));
        assert_same('Parts made in India.', Settings::get('seo', 'default_description'));
        assert_same('Example Industries', Settings::get('website', 'site_name'));
        assert_true((bool) Settings::get('website', 'smooth_scroll'), 'the package keeps the scrolling as designed');
        assert_same($email, Settings::get('website', 'contact_email'), 'keys outside the allow-list are ignored: no contact details from a package');
        assert_same(false, (bool) Settings::get('seo', 'noindex_site'), 'a package cannot hide the site from search engines');
        $share = (string) Settings::get('seo', 'default_og_image');
        assert_true(str_starts_with($share, '/media/'), 'the default share image is the imported file');
        assert_same('The plant gate', DB::value('SELECT alt_text FROM media WHERE url = ?', [$share]), 'the package alt text replaces the file-name alt');

        $page = DB::first("SELECT * FROM pages WHERE slug = 'seo-import' AND deleted_at IS NULL");
        assert_same('CollectionPage', $page['schema_type']);
        assert_same('plant gate, etched parts', $page['primary_keywords'], 'a package carries its primary keywords');
        assert_same($share, DB::value('SELECT url FROM media WHERE id = ?', [$page['og_image_id']]));
        $html = dispatch(fake_request('GET', '/seo-import'))->body;
        assert_contains('"legalName":"Example Industries Private Limited"', $html);
        assert_true(isset($ld($html)['CollectionPage']));
    } finally {
        foreach ($keep as $group => $data) {
            if ($data === null || $data === false) {
                DB::query('DELETE FROM settings WHERE `group` = ?', [$group]);
            } else {
                DB::query('UPDATE settings SET data = ? WHERE `group` = ?', [$data, $group]);
            }
        }
        Settings::flush();
    }
});

test('the SEO checks read a page builder page as visitors see it', function () use ($india): void {
    $layout = App\Builder\Layout::normalize(['elements' => [['type' => 'container', 'children' => [
        ['type' => 'heading', 'settings' => ['title' => 'Etched speaker grills', 'tag' => 'h1']],
        ['type' => 'text', 'settings' => ['content' => '<p>' . str_repeat('Stainless steel grills are photo chemically etched and press formed at the plant. ', 6) . '</p>']],
        ['type' => 'heading', 'settings' => ['title' => 'How are the grills made?', 'tag' => 'h2']],
        ['type' => 'image', 'settings' => ['src' => '/media/seo-test/grill.jpg', 'alt' => 'An etched speaker grill']],
        ['type' => 'image', 'settings' => ['src' => '/media/seo-test/line.jpg', 'alt' => '']],
        ['type' => 'button', 'settings' => ['text' => 'Contact us', 'link' => '/contact']],
        ['type' => 'accordion', 'settings' => ['schema' => true, 'items' => [['title' => 'Which finishes are offered?', 'content' => '<p>Brushed and mirror finishes.</p>']]]],
    ]]]]);
    $id = DB::insert('pages', ['country_id' => $india(), 'title' => 'Builder SEO page', 'slug' => 'builder-seo-' . bin2hex(random_bytes(3)), 'status' => 'PUBLISHED', 'published_at' => now(),
        'seo_description' => 'Etched stainless steel speaker grills, made at the plant, in a description long enough to pass.',
        'primary_keywords' => 'speaker grills', 'editor' => 'builder', 'builder_layout' => App\Builder\Layout::encode($layout)]);
    $report = App\Services\SeoAnalysis::forPage(DB::first('SELECT * FROM pages WHERE id = ?', [$id]));
    $labels = array_column($report['checks'], 'status', 'label');

    assert_false(isset($labels['0 words of content']), 'the words in builder elements are counted');
    $words = (int) preg_replace('/\D.*/', '', (string) array_values(array_filter(array_keys($labels), static fn ($l) => str_ends_with($l, 'words of content')))[0]);
    assert_true($words >= 70, "builder text is counted ($words words)");
    assert_same('pass', $labels['Has one main heading (H1)'] ?? null);
    assert_same('warn', $labels['1 of 2 images have alt text'] ?? null, 'the image without alt text is caught');
    assert_true(isset($labels['FAQ with 1 question(s) (FAQPage schema)']), 'an accordion with FAQ schema counts as an FAQ');
    $kw = array_values(array_filter(array_keys($labels), static fn ($l) => str_starts_with($l, 'Keyword "speaker grills"')))[0] ?? '';
    assert_not_contains(' 0 mention', $kw, 'the keyword is found in builder text');
});

test('the SEO reader skips hidden copies, scripts and in-page links', function (): void {
    $r = App\Services\SeoAnalysis::readHtml(
        '<h1>Main</h1><h2>Second</h2><h1>Third</h1>'
        . '<ul><li>Since 2003</li></ul><ul aria-hidden="true"><li>Since 2003</li></ul>'
        . '<script>var hidden = "do not count these words";</script>'
        . '<a href="/about">About</a><a href="#top">Top</a><a href="javascript:void(0)">x</a>'
        . '<img src="a.jpg" alt="Plant"><img src="b.jpg" alt="" role="presentation">'
    );
    assert_same(2, $r['h1']);
    assert_same(['Main', 'Second', 'Third'], $r['headings']);
    assert_same(1, substr_count($r['text'], 'Since 2003'), 'the hidden copy of a scrolling strip is not counted twice');
    assert_not_contains('do not count', $r['text']);
    assert_same(1, $r['links']);
    assert_same(1, $r['images'], 'a decorative image is left out');
    assert_same(1, $r['imagesWithAlt']);
});
