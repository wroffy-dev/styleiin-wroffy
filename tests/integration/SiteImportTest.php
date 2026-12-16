<?php

declare(strict_types=1);

use App\Builder\Layout;
use App\Builder\Transfer;
use App\Core\DB;
use App\Core\Request;

/** Build a site package in a temp file. @param array<string,string> $files */
$package = static function (array $manifest, array $files): string {
    $path = tempnam(sys_get_temp_dir(), 'pkg') . '.zip';
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('manifest.json', json_encode($manifest));
    foreach ($files as $name => $data) {
        $zip->addFromString($name, $data);
    }
    $zip->close();
    return $path;
};
$upload = static function (string $zip, array $body = []): App\Core\Response {
    $req = fake_request('POST', '/admin/site-import', $body + ['existing' => 'draft', 'templates' => '1', 'menus' => '1', 'redirects' => '1']);
    return dispatch(new Request('POST', $req->path, [], $req->body, ['package' => ['name' => 'site.zip', 'type' => 'application/zip', 'tmp_name' => $zip, 'size' => filesize($zip), 'error' => UPLOAD_ERR_OK]], $req->server, []));
};
// A 1x1 PNG.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
// Package layouts are written raw: "pkg:media/…" only becomes a real address on import.
$layout = static fn (array $elements) => json_encode(['format' => 'builder-layout', 'version' => 1, 'kind' => 'page', 'name' => 'x', 'layout' => ['version' => 1, 'elements' => $elements]]);

test('a site package becomes draft pages with their images, forms, templates, menus and redirects', function () use ($package, $upload, $png, $layout): void {
    $india = (int) DB::value("SELECT id FROM countries WHERE code = 'IN'");
    DB::insert('pages', ['country_id' => $india, 'title' => 'Already here', 'slug' => 'imp-existing', 'status' => 'PUBLISHED', 'published_at' => now()]);
    $zip = $package([
        'format' => 'site-package', 'version' => 1, 'name' => 'example.com',
        'pages' => [
            ['file' => 'pages/about.json', 'title' => 'About us', 'slug' => 'imp-about', 'seo_title' => 'About | Example', 'seo_description' => 'Who we are.'],
            ['file' => 'pages/existing.json', 'title' => 'Already here', 'slug' => 'imp-existing'],
            ['file' => 'pages/about.json', 'title' => 'Blog', 'slug' => 'blog'],
            ['file' => '../evil.json', 'title' => 'Evil', 'slug' => 'imp-evil'],
        ],
        'templates' => [['file' => 'templates/header.json', 'kind' => 'header', 'name' => 'Imported header']],
        'forms' => [['slug' => 'imp-get-in-touch', 'name' => 'Get In Touch', 'submit_label' => 'Send', 'fields' => [
            ['type' => 'NAME', 'label' => 'Name', 'name' => 'name', 'placeholder' => 'Name', 'required' => true],
            ['type' => 'EMAIL', 'label' => 'Email', 'name' => 'email', 'required' => true],
            ['type' => 'BOGUS', 'label' => 'Nope'],
        ]]],
        'menus' => ['HEADER' => [['label' => 'Home', 'url' => '/'], ['label' => 'Firewall', 'url' => '/imp-about', 'children' => [['label' => 'Sophos', 'url' => '/sophos']]], ['label' => 'Bad', 'url' => 'javascript:alert(1)']]],
        'redirects' => [['from' => '/old-about', 'to' => '/imp-about'], ['from' => 'no-slash', 'to' => '/x']],
    ], [
        'pages/about.json' => $layout([['type' => 'container', 'children' => [
            ['type' => 'heading', 'settings' => ['title' => 'About heading']],
            ['type' => 'image', 'settings' => ['src' => 'pkg:media/2023/team.png', 'alt' => 'Team']],
            ['type' => 'text', 'settings' => ['content' => '<p><img src="pkg:media/2023/team.png" alt=""> Missing: <img src="pkg:media/nope.png" alt=""></p>']],
            ['type' => 'form', 'settings' => ['form' => 'imp-get-in-touch']],
        ]]]),
        'pages/existing.json' => $layout([['type' => 'container', 'children' => [['type' => 'heading', 'settings' => ['title' => 'Imported over existing']]]]]),
        'templates/header.json' => Transfer::export(['elements' => [['type' => 'container', 'children' => [['type' => 'site_logo', 'settings' => []]]]]], 'header', 'Imported header'),
        'media/2023/team.png' => $png,
        'media/2023/not-an-image.png' => '<?php echo 1;',
    ]);
    sign_in_as('admin');
    $res = $upload($zip);
    unlink($zip);
    assert_same(200, $res->status, substr($res->body, 0, 300));
    assert_contains('Site imported', $res->body);

    $about = DB::first("SELECT * FROM pages WHERE country_id = ? AND slug = 'imp-about'", [$india]);
    assert_same('DRAFT', $about['status'], 'imported pages are never live by themselves');
    assert_same('builder', $about['editor']);
    assert_same('About | Example', $about['seo_title']);
    $json = (string) $about['builder_layout'];
    $url = (string) DB::value("SELECT url FROM media WHERE filename = 'team.png' ORDER BY id DESC LIMIT 1");
    assert_true($url !== '');
    assert_contains(str_replace('/', '\/', $url), json_encode(Layout::decode($json)), 'image addresses point at the uploaded file');
    assert_not_contains('pkg:', $json);
    assert_same(null, DB::value("SELECT id FROM media WHERE filename = 'not-an-image.png'"), 'files that are not real images are refused');
    assert_contains('not-an-image.png', $res->body, 'and reported');

    $existing = DB::first("SELECT * FROM pages WHERE country_id = ? AND slug = 'imp-existing'", [$india]);
    assert_same('PUBLISHED', $existing['status']);
    assert_contains('Imported over existing', (string) $existing['builder_draft'], 'an existing page gets the import as its draft');
    assert_not_contains('Imported over existing', dispatch(fake_request('GET', '/imp-existing'))->body, 'its live version is unchanged');

    assert_same(null, DB::value("SELECT id FROM pages WHERE country_id = ? AND slug = 'blog'", [$india]), 'reserved addresses are skipped');
    assert_same(null, DB::value("SELECT id FROM pages WHERE slug = 'imp-evil'"), 'paths outside the package are never read');

    $form = DB::first("SELECT * FROM forms WHERE slug = 'imp-get-in-touch'");
    assert_same('Send', $form['submit_label']);
    assert_same(2, (int) DB::value('SELECT COUNT(*) FROM form_fields WHERE form_id = ?', [$form['id']]), 'unknown field types are dropped');

    $tpl = DB::first("SELECT * FROM builder_templates WHERE name = 'Imported header'");
    assert_same('header', $tpl['kind']);
    assert_same(0, (int) $tpl['is_default'], 'the header is not made active');

    $nav = (int) DB::value("SELECT id FROM navigations WHERE country_id = ? AND location = 'HEADER'", [$india]);
    $items = DB::all('SELECT label, url, parent_id FROM navigation_items WHERE navigation_id = ? ORDER BY id', [$nav]);
    assert_same(['Home', 'Firewall', 'Sophos', 'Bad'], array_column($items, 'label'));
    assert_true($items[2]['parent_id'] !== null, 'sub-menus keep their parent');
    assert_same(null, $items[3]['url'], 'unsafe links are dropped');

    assert_same('/imp-about', DB::value("SELECT destination FROM redirects WHERE source = '/old-about'"));
});

test('"Replace everything" overwrites existing pages, forms, header and menus and publishes', function () use ($package, $upload, $layout): void {
    $india = (int) DB::value("SELECT id FROM countries WHERE code = 'IN'");
    $old = DB::insert('pages', ['country_id' => $india, 'title' => 'Old title', 'slug' => 'rep-page', 'status' => 'DRAFT', 'editor' => 'builder',
        'builder_layout' => Layout::encode(['version' => 1, 'elements' => [['type' => 'container', 'children' => [['type' => 'heading', 'settings' => ['title' => 'Old live heading']]]]]])]);
    $formId = DB::insert('forms', ['name' => 'Old form', 'slug' => 'rep-form', 'is_active' => 1, 'submit_label' => 'Old', 'success_message' => 'Thanks']);
    DB::insert('form_fields', ['form_id' => $formId, 'type' => 'TEXT', 'label' => 'Old field', 'name' => 'old_field', 'sort_order' => 1, 'is_enabled' => 1]);
    $tplId = DB::insert('builder_templates', ['name' => 'Rep header', 'kind' => 'header', 'layout' => Layout::encode(['version' => 1, 'elements' => []])]);
    $make = static fn (string $heading) => $package([
        'format' => 'site-package', 'version' => 1, 'name' => 'rep.example',
        'pages' => [['file' => 'pages/p.json', 'title' => 'New title', 'slug' => 'rep-page'], ['file' => 'pages/p.json', 'title' => 'Brand new', 'slug' => 'rep-new']],
        'templates' => [['file' => 'templates/header.json', 'kind' => 'header', 'name' => 'Rep header']],
        'forms' => [['slug' => 'rep-form', 'name' => 'New form', 'submit_label' => 'Send now', 'fields' => [['type' => 'EMAIL', 'label' => 'Email', 'name' => 'email', 'required' => true]]]],
        'menus' => ['HEADER' => [['label' => 'Only item', 'url' => '/rep-page']]],
    ], [
        'pages/p.json' => $layout([['type' => 'container', 'children' => [['type' => 'heading', 'settings' => ['title' => $heading]]]]]),
        'templates/header.json' => Transfer::export(['elements' => [['type' => 'container', 'children' => [['type' => 'heading', 'settings' => ['title' => 'Rep header text']]]]]], 'header', 'Rep header'),
    ]);
    sign_in_as('admin');
    $zip = $make('Replaced heading');
    $res = $upload($zip, ['replace' => '1', 'existing' => 'skip', 'templates' => '', 'menus' => '']);
    unlink($zip);
    assert_same(200, $res->status, substr($res->body, 0, 300));
    assert_contains('Replaced the live site', $res->body);

    $page = DB::first('SELECT * FROM pages WHERE id = ?', [$old]);
    assert_same('PUBLISHED', $page['status'], 'replaced pages go live');
    assert_same('New title', $page['title']);
    assert_same(null, $page['builder_draft']);
    $live = dispatch(fake_request('GET', '/rep-page'))->body;
    assert_contains('Replaced heading', $live);
    assert_not_contains('Old live heading', $live);
    assert_same('PUBLISHED', DB::value("SELECT status FROM pages WHERE country_id = ? AND slug = 'rep-new'", [$india]), 'new pages are published too');

    $form = DB::first('SELECT * FROM forms WHERE id = ?', [$formId]);
    assert_same(['New form', 'Send now'], [$form['name'], $form['submit_label']], 'the form with the same key is replaced');
    assert_same(['email'], DB::column('SELECT name FROM form_fields WHERE form_id = ?', [$formId]));

    assert_same(1, (int) DB::value("SELECT COUNT(*) FROM builder_templates WHERE name = 'Rep header'"), 'the template of the same name is overwritten, not duplicated');
    assert_contains('Rep header text', (string) DB::value('SELECT layout FROM builder_templates WHERE id = ?', [$tplId]));
    assert_same($tplId, (int) DB::value("SELECT id FROM builder_templates WHERE kind = 'header' AND is_default = 1"), 'and made the active header');

    $nav = (int) DB::value("SELECT id FROM navigations WHERE country_id = ? AND location = 'HEADER'", [$india]);
    assert_same(['Only item'], DB::column('SELECT label FROM navigation_items WHERE navigation_id = ?', [$nav]), 'menus are replaced');

    // Importing again replaces again; the earlier version stays in the history.
    $zip = $make('Second version');
    $upload($zip, ['replace' => '1']);
    unlink($zip);
    assert_contains('Second version', dispatch(fake_request('GET', '/rep-page'))->body);
    assert_true((int) DB::value("SELECT COUNT(*) FROM builder_revisions WHERE owner_type = 'page' AND owner_id = ?", [$old]) >= 2);
    DB::query("UPDATE builder_templates SET is_default = 0 WHERE id = ?", [$tplId]);
});

test('images keep their folder and name, re-imports reuse them, and old image addresses redirect', function () use ($package, $upload, $png, $layout): void {
    $make = static fn () => $package([
        'format' => 'site-package', 'version' => 1, 'name' => 'keep.example',
        'pages' => [['file' => 'pages/p.json', 'title' => 'Keep', 'slug' => 'keep-page']],
        'media_sources' => ['media/2019/04/Keep-Logo.png' => ['/wp-content/uploads/2019/04/Keep-Logo.png', '/wp-content/uploads/2019/04/Keep-Logo-300x100.png', 'not-a-path']],
    ], [
        'pages/p.json' => $layout([['type' => 'container', 'children' => [['type' => 'image', 'settings' => ['src' => 'pkg:media/2019/04/Keep-Logo.png', 'alt' => 'Logo']]]]]),
        'media/2019/04/Keep-Logo.png' => $png,
    ]);
    // A file left by an earlier run of the suite would take the address.
    $left = App\Services\Storage::localPath('2019/04/keep-logo.png');
    if ($left !== null) {
        unlink($left);
    }
    sign_in_as('admin');
    $zip = $make();
    $res = $upload($zip, ['replace' => '1', 'redirects' => '1']);
    assert_same(200, $res->status, substr($res->body, 0, 300));
    $url = (string) DB::value("SELECT url FROM media WHERE storage_key = '2019/04/keep-logo.png'");
    assert_true(str_ends_with($url, '/2019/04/keep-logo.png'), 'the image keeps its folder and name: ' . $url);
    assert_contains($url, $res->body, 'the report lists the new image address');
    assert_same($url, DB::value('SELECT destination FROM redirects WHERE source = ?', ['/wp-content/uploads/2019/04/keep-logo.png']));
    assert_same($url, DB::value('SELECT destination FROM redirects WHERE source = ?', ['/wp-content/uploads/2019/04/keep-logo-300x100.png']), 'resized copies redirect too');
    $count = (int) DB::value("SELECT COUNT(*) FROM media WHERE filename = 'Keep-Logo.png'");

    $upload($zip, ['replace' => '1', 'redirects' => '1']);
    unlink($zip);
    assert_same($count, (int) DB::value("SELECT COUNT(*) FROM media WHERE filename = 'Keep-Logo.png'"), 'importing again reuses the image');
    assert_contains($url, (string) DB::value("SELECT builder_layout FROM pages WHERE slug = 'keep-page'"));
    $old = dispatch(fake_request('GET', '/wp-content/uploads/2019/04/Keep-Logo.png'));
    assert_same(301, $old->status, 'the old address redirects');
});

test('blog articles go into the blog at their address, with image, category, tags and date', function () use ($package, $upload, $png): void {
    $india = (int) DB::value("SELECT id FROM countries WHERE code = 'IN'");
    DB::insert('blog_posts', ['country_id' => $india, 'title' => 'Old', 'slug' => 'imp-post-existing', 'status' => 'PUBLISHED', 'published_at' => now(), 'content' => '<p>Old body</p>', 'excerpt' => 'Old']);
    $make = static fn (string $body) => $package([
        'format' => 'site-package', 'version' => 1, 'name' => 'blog.example',
        'posts' => [
            ['slug' => 'imp-post', 'title' => 'Imported post', 'file' => 'posts/imp-post.html', 'image' => 'pkg:media/2024/06/cover.png', 'category' => 'Imp Workspace',
             'tags' => ['Imp Tips', ''], 'published_at' => '2024-06-24', 'seo_title' => 'Imported | Blog', 'seo_description' => 'About it.'],
            ['slug' => 'imp-post-existing', 'title' => 'Existing post', 'content' => '<p>New body</p>'],
            ['slug' => 'imp-post-evil', 'title' => 'Evil', 'file' => '../evil.html'],
        ],
    ], [
        'posts/imp-post.html' => '<h2>Hello</h2><p>' . $body . ' <img src="pkg:media/2024/06/cover.png" alt="c"></p><script>alert(1)</script>',
        'media/2024/06/cover.png' => $png,
    ]);
    sign_in_as('admin');
    $zip = $make('First body');
    $res = $upload($zip);
    unlink($zip);
    assert_same(200, $res->status, substr($res->body, 0, 300));
    assert_contains('Blog articles', $res->body);
    $post = DB::first("SELECT * FROM blog_posts WHERE country_id = ? AND slug = 'imp-post'", [$india]);
    assert_same('DRAFT', $post['status'], 'imported articles are drafts by default');
    assert_same('2024-06-24 00:00:00', $post['published_at'], 'the original date is kept for when it is published');
    assert_contains('First body', $post['content']);
    assert_not_contains('<script', $post['content']);
    assert_not_contains('pkg:', $post['content']);
    $cover = (string) DB::value('SELECT url FROM media WHERE id = ?', [$post['featured_image_id']]);
    assert_true($cover !== '' && str_contains($post['content'], $cover), 'the cover is the featured image and images in the text point at it');
    assert_same('Imp Workspace', DB::value('SELECT name FROM blog_categories WHERE id = ?', [$post['category_id']]));
    assert_same(['Imp Tips'], DB::column('SELECT t.name FROM blog_post_tags pt JOIN blog_tags t ON t.id = pt.tag_id WHERE pt.post_id = ?', [$post['id']]));
    assert_same('Imported | Blog', $post['seo_title']);
    assert_contains('Old body', (string) DB::value("SELECT content FROM blog_posts WHERE slug = 'imp-post-existing'"), 'an existing article is left alone');
    assert_same(null, DB::value("SELECT id FROM blog_posts WHERE slug = 'imp-post-evil'"));

    // Replace everything: published at its address, existing articles overwritten, nothing duplicated.
    $zip = $make('Second body');
    $res = $upload($zip, ['replace' => '1']);
    unlink($zip);
    assert_same(200, $res->status, substr($res->body, 0, 300));
    $post = DB::first("SELECT * FROM blog_posts WHERE country_id = ? AND slug = 'imp-post'", [$india]);
    assert_same('PUBLISHED', $post['status']);
    assert_same('2024-06-24 00:00:00', $post['published_at']);
    assert_same(1, (int) DB::value("SELECT COUNT(*) FROM blog_posts WHERE slug = 'imp-post'"));
    assert_contains('New body', (string) DB::value("SELECT content FROM blog_posts WHERE slug = 'imp-post-existing'"));
    $live = dispatch(fake_request('GET', '/blog/imp-post'));
    assert_same(200, $live->status);
    assert_contains('Second body', $live->body);
});

test('site import is hidden from the menu, needs a signed-in administrator and a real package', function () use ($package, $upload): void {
    App\Core\Session::useMemory();
    App\Core\Auth::reset();
    assert_same(404, dispatch(fake_request('GET', '/admin/site-import'))->status, 'signed out: not found');
    sign_in_as('sales');
    assert_same(403, dispatch(fake_request('GET', '/admin/site-import'))->status);
    sign_in_as('content-marketing');
    assert_same(403, dispatch(fake_request('GET', '/admin/site-import'))->status, 'editing pages is not enough');
    sign_in_as('admin');
    assert_same(200, dispatch(fake_request('GET', '/admin/site-import'))->status);
    assert_not_contains('href="/admin/site-import"', dispatch(fake_request('GET', '/admin'))->body, 'not in the admin menu');
    $zip = $package(['format' => 'something-else'], []);
    $res = $upload($zip);
    unlink($zip);
    assert_same(302, $res->status, 'a bad package is refused with a message');
    $tmp = tempnam(sys_get_temp_dir(), 'nz');
    file_put_contents($tmp, 'not a zip');
    assert_same(302, $upload($tmp)->status);
    unlink($tmp);
});

test('manufacturing records in a package arrive as unverified drafts, matched by name on re-import', function () use ($package, $upload, $png): void {
    $make = static fn (string $city, string $status) => $package([
        'format' => 'site-package', 'version' => 1, 'name' => 'mfg.example',
        'manufacturing' => [
            'facilities' => [
                ['name' => 'Imp Unit 1', 'legal_entity' => 'Imp Industries Private Limited', 'city' => $city, 'state' => 'Haryana', 'country' => 'India',
                 'processes' => ['Stamping', 'Welding'], 'image' => 'pkg:media/units/unit-1.png', 'status' => $status, 'verified' => '1'],
                ['legal_entity' => 'No name'],
            ],
            'capabilities' => [['name' => 'Imp Stamping', 'process_steps' => [['title' => 'Blanking', 'text' => 'Cut to size']], 'lifecycle' => 'CURRENT']],
            'partners' => [['name' => 'Imp Partner Co', 'country' => 'Japan']],
            'certifications' => [['name' => 'Imp ISO 9001', 'holder_entity' => 'Imp Industries Private Limited']],
            'milestones' => [['year' => 2003, 'title' => 'Imp founded']],
            'bogus' => [['name' => 'x']],
        ],
    ], ['media/units/unit-1.png' => $png]);

    sign_in_as('admin');
    $zip = $make('Gurugram', 'PUBLISHED');
    $res = $upload($zip);
    unlink($zip);
    assert_same(200, $res->status, substr($res->body, 0, 300));
    assert_contains('Manufacturing records', $res->body);
    assert_contains('Facility &quot;#2&quot; was not imported', $res->body, 'a record without a name is reported');
    $unit = DB::first("SELECT * FROM manufacturing_units WHERE name = 'Imp Unit 1' AND deleted_at IS NULL");
    assert_true($unit !== null);
    assert_same('DRAFT', $unit['status'], 'a package cannot publish a record');
    assert_same(0, (int) $unit['verified'], 'a package cannot verify a record, even when it says so');
    assert_same(['Stamping', 'Welding'], json_decode((string) $unit['processes'], true));
    assert_contains('/unit-1', (string) DB::value('SELECT url FROM media WHERE id = ?', [$unit['image_id']]), 'the photo is the imported image');
    assert_same(1, (int) DB::value("SELECT COUNT(*) FROM capabilities WHERE name = 'Imp Stamping' AND deleted_at IS NULL"));
    assert_same(1, (int) DB::value("SELECT COUNT(*) FROM technology_partners WHERE name = 'Imp Partner Co' AND deleted_at IS NULL"));
    assert_same(1, (int) DB::value("SELECT COUNT(*) FROM certifications WHERE name = 'Imp ISO 9001' AND deleted_at IS NULL"));
    assert_same(1, (int) DB::value("SELECT COUNT(*) FROM milestones WHERE title = 'Imp founded' AND deleted_at IS NULL"));

    // A verifier checks it; a plain re-import keeps it, a replace overwrites it and it needs checking again.
    DB::update('manufacturing_units', ['verified' => 1, 'status' => 'PUBLISHED'], ['id' => $unit['id']]);
    $zip = $make('Manesar', 'DRAFT');
    $upload($zip);
    $row = DB::first('SELECT * FROM manufacturing_units WHERE id = ?', [$unit['id']]);
    assert_same('Gurugram', $row['city'], 'an existing record is kept');
    assert_same(1, (int) $row['verified']);
    $res = $upload($zip, ['replace' => '1']);
    unlink($zip);
    assert_same(200, $res->status, substr($res->body, 0, 300));
    assert_same(1, (int) DB::value("SELECT COUNT(*) FROM manufacturing_units WHERE name = 'Imp Unit 1' AND deleted_at IS NULL"), 'nothing duplicated');
    $row = DB::first('SELECT * FROM manufacturing_units WHERE id = ?', [$unit['id']]);
    assert_same('Manesar', $row['city']);
    assert_same(0, (int) $row['verified'], 'replaced facts must be verified again');
    assert_same('DRAFT', $row['status']);

    // Staff who cannot edit manufacturing records get a note instead.
    sign_in_as('sales');
    $zip = $make('Rohtak', 'DRAFT');
    $res = $upload($zip, ['replace' => '1']);
    unlink($zip);
    if ($res->status === 200) {
        assert_same('Manesar', (string) DB::value('SELECT city FROM manufacturing_units WHERE id = ?', [$unit['id']]));
    }
});

test('a package can set the theme and brand values when it replaces the site; bad values are reported, not applied', function () use ($package, $upload): void {
    $website = DB::value("SELECT data FROM settings WHERE `group` = 'website'");
    $footer = DB::value("SELECT data FROM settings WHERE `group` = 'footer'");
    try {
        sign_in_as('admin');
        $zip = $package(['format' => 'site-package', 'version' => 1, 'name' => 'theme.example', 'pages' => [],
            'settings' => ['website' => ['site_theme' => 'showcase', 'color_primary' => '#0F7C7A', 'heading_font' => 'Sora', 'heading_weight' => '600',
                'body_font' => 'Not A Font', 'color_text' => 'red; background:url(x)', 'site_tagline' => 'ignored']]], []);
        $res = $upload($zip, ['replace' => '1']);
        unlink($zip);
        assert_same(200, $res->status, substr($res->body, 0, 300));
        App\Services\Settings::flush();
        assert_same('showcase', App\Services\Settings::get('website', 'site_theme'));
        assert_same('999px', App\Services\Settings::get('website', 'button_radius'), 'the theme\'s starting values are applied');
        assert_same('#0F7C7A', App\Services\Settings::get('website', 'color_primary'), 'the package\'s brand values win');
        assert_same(['Sora', '600'], [App\Services\Settings::get('website', 'heading_font'), App\Services\Settings::get('website', 'heading_weight')]);
        assert_true(App\Services\Settings::get('website', 'body_font') !== 'Not A Font', 'an unknown font is not applied');
        assert_true(App\Services\Settings::get('website', 'color_text') !== 'red; background:url(x)', 'an invalid colour is not applied');
        assert_contains('body_font', $res->body, 'the refused value is named in the report');

        // Without "replace" a package never changes the running site's look.
        App\Services\Settings::save('website', ['site_theme' => 'default'], true);
        $zip = $package(['format' => 'site-package', 'version' => 1, 'name' => 'theme.example', 'pages' => [], 'settings' => ['website' => ['site_theme' => 'showcase']]], []);
        $upload($zip);
        unlink($zip);
        App\Services\Settings::flush();
        assert_same('default', App\Services\Settings::get('website', 'site_theme'));
    } finally {
        foreach (['website' => $website, 'footer' => $footer] as $group => $data) {
            if ($data === null || $data === false) {
                DB::query('DELETE FROM settings WHERE `group` = ?', [$group]);
            } else {
                DB::query('UPDATE settings SET data = ? WHERE `group` = ?', [$data, $group]);
            }
        }
        App\Services\Settings::flush();
    }
});

test('a package can set the site logos from its own images; a missing logo is reported and the header shows the new one', function () use ($package, $upload, $png): void {
    $website = DB::value("SELECT data FROM settings WHERE `group` = 'website'");
    try {
        sign_in_as('admin');
        $logo = $png . 'logo-' . bin2hex(random_bytes(4)); // a distinct file, so it is not matched to an earlier import
        $zip = $package(['format' => 'site-package', 'version' => 1, 'name' => 'logo.example', 'pages' => [],
            'settings' => ['website' => ['site_name' => 'Logo Test Co', 'logo_url' => 'pkg:media/brand/logo.png', 'logo_dark_url' => 'pkg:media/brand/missing.png']]],
            ['media/brand/logo.png' => $logo]);
        $res = $upload($zip, ['replace' => '1']);
        unlink($zip);
        assert_same(200, $res->status, substr($res->body, 0, 300));
        App\Services\Settings::flush();
        $url = (string) App\Services\Settings::get('website', 'logo_url');
        assert_true(str_starts_with($url, '/media/') && str_contains($url, 'logo'), 'the logo is the imported image: ' . $url);
        assert_same('Logo Test Co', DB::value('SELECT alt_text FROM media WHERE url = ?', [$url]), 'the logo is described by the site name');
        assert_contains('logo for dark backgrounds in the package was not found', $res->body);
        $page = dispatch(fake_request('GET', '/'));
        assert_contains('src="' . $url . '"', $page->body, 'the header shows the logo');
    } finally {
        if ($website === null || $website === false) {
            DB::query("DELETE FROM settings WHERE `group` = 'website'");
        } else {
            DB::query("UPDATE settings SET data = ? WHERE `group` = 'website'", [$website]);
        }
        App\Services\Settings::flush();
    }
});
