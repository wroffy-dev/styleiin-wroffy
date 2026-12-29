<?php

declare(strict_types=1);

use App\Builder\Layout;
use App\Builder\Renderer;
use App\Cms\Icons;
use App\Cms\Ui;
use App\Core\DB;

/*
 * Fixes from the UI/UX review of the three public sites: accessible menu and
 * form markup, image sizes and loading priority, contact icons and the link
 * below a feature grid.
 */

$render = static function (string $type, array $settings): string {
    $layout = Layout::normalize(['elements' => [['type' => 'container', 'children' => [['type' => $type, 'settings' => $settings]]]]]);
    return Renderer::render($layout, ['editor' => false])['html'];
};

test('the header marks the current page and the menu button has open and close icons', function (): void {
    $country = (int) DB::value("SELECT id FROM countries WHERE code = 'IN'");
    $pageId = DB::insert('pages', ['country_id' => $country, 'title' => 'UX current', 'slug' => 'ux-current', 'status' => 'PUBLISHED', 'published_at' => now()]);
    $navId = (int) (DB::value("SELECT id FROM navigations WHERE country_id = ? AND location = 'HEADER'", [$country])
        ?: DB::insert('navigations', ['country_id' => $country, 'name' => 'Header', 'location' => 'HEADER']));
    $itemId = DB::insert('navigation_items', ['navigation_id' => $navId, 'label' => 'UX current', 'link_type' => 'INTERNAL', 'url' => '/ux-current', 'sort_order' => 999]);
    try {
        $body = dispatch(fake_request('GET', '/ux-current'))->body;
        assert_contains('data-nav-toggle', $body, 'the theme header is used');
        assert_contains('icon icon-open', $body);
        assert_contains('icon icon-close', $body, 'the button shows a close icon while the menu is open');
        assert_true((bool) preg_match('#<a href="/ux-current" class="active[^"]*" aria-current="page"#', $body), 'the current page is announced in the main menu');
        assert_true((bool) preg_match('#<a href="/ux-current" aria-current="page">#', $body), 'and in the mobile menu');
        $other = dispatch(fake_request('GET', '/'))->body;
        assert_not_contains('href="/ux-current" class="active', $other);
    } finally {
        DB::delete('navigation_items', ['id' => $itemId]);
        DB::delete('pages', ['id' => $pageId]);
    }
});

test('images from the media library carry their size, and only one loads with high priority', function (): void {
    $key = 'ux-review/size-test.jpg';
    $id = DB::insert('media', ['filename' => 'size-test.jpg', 'storage_key' => $key, 'url' => '/media/' . $key, 'mime_type' => 'image/jpeg', 'size' => 1000, 'width' => 1600, 'height' => 900]);
    try {
        Ui::resetPage();
        $first = Ui::img('/media/' . $key, 'One', '', false);
        $second = Ui::img('/media/' . $key, 'Two', '', false);
        $lazy = Ui::img('/media/' . $key, 'Three');
        assert_contains('width="1600" height="900"', $first, 'the browser can reserve the space');
        assert_contains('fetchpriority="high"', $first);
        assert_not_contains('fetchpriority', $second, 'a second eager image does not compete');
        assert_not_contains('loading="lazy"', $second);
        assert_contains('loading="lazy"', $lazy);
        assert_contains('width="1600" height="900"', $lazy);
        assert_not_contains('width=', Ui::img('https://example.com/pic.jpg', 'External'), 'unknown images get no made-up size');
        Ui::resetPage();
        assert_contains('fetchpriority="high"', Ui::img('/media/' . $key, 'Next page', '', false), 'each page has its own');
    } finally {
        DB::delete('media', ['id' => $id]);
        Ui::resetPage();
    }
});

test('contact lines in a form block get contact icons, not ticks', function () use ($render): void {
    make_form('ux-contact', [['name' => 'email', 'label' => 'Email', 'type' => 'EMAIL', 'is_required' => 1, 'help_text' => 'We reply here.']]);
    $bullets = ['Phone: [To be confirmed: phone number]', 'Email: [To be confirmed: enquiry email address]', 'Registered office: [To be confirmed: address]'];

    $contact = $render('block.formBlock', ['form_slug' => 'ux-contact', 'heading' => 'Send an enquiry', 'bullets' => $bullets, 'bullet_style' => 'contact']);
    assert_contains(Icons::svg('phone', 'icon', 20), $contact);
    assert_contains(Icons::svg('mail', 'icon', 20), $contact);
    assert_contains(Icons::svg('map-pin', 'icon', 20), $contact);
    assert_not_contains(Icons::svg('check-circle', 'icon', 20), $contact, 'a tick would read as "confirmed"');
    assert_true((bool) preg_match('#<input id="([^"]+)-email"[^>]*aria-describedby="\1-email-help"#', $contact), 'help text is read with its field');

    $ticks = $render('block.formBlock', ['form_slug' => 'ux-contact', 'bullets' => ['Free sample']]);
    assert_contains(Icons::svg('check-circle', 'icon', 20), $ticks, 'ticks stay the default');
    $none = $render('block.formBlock', ['form_slug' => 'ux-contact', 'bullets' => ['Plain'], 'bullet_style' => 'none']);
    assert_not_contains('<svg', explode('form-block-form', $none)[0]);
});

test('a feature grid can have one link below it instead of a link on one card', function () use ($render): void {
    $items = [['icon' => 'grid', 'title' => 'A', 'text' => '', 'link_label' => '', 'link_url' => ''], ['icon' => 'grid', 'title' => 'B', 'text' => '', 'link_label' => '', 'link_url' => '']];
    $html = $render('block.featureGrid', ['items' => $items, 'more_label' => 'All products', 'more_url' => '/products']);
    assert_contains('<p class="grid-more"><a class="text-link" href="/products">All products', $html);
    assert_not_contains('grid-more', $render('block.featureGrid', ['items' => $items]), 'nothing when no link is set');
});

test('fonts with a local copy load from this site; other fonts still come from Google', function (): void {
    $local = App\Services\BrandStyle::fontLinks(['body_font' => 'Inter', 'body_weight' => '400', 'heading_font' => 'Sora', 'heading_weight' => '600']);
    assert_contains('src:url(/assets/fonts/inter-latin.woff2) format("woff2")', $local);
    assert_contains('font-weight:100 900', $local, 'the variable font covers every weight');
    assert_contains('/assets/fonts/sora-latin-600.woff2', $local);
    assert_contains('<link rel="preload" href="/assets/fonts/inter-latin.woff2" as="font" type="font/woff2" crossorigin>', $local, 'the body font is preloaded');
    assert_contains('<link rel="preload" href="/assets/fonts/sora-latin-600.woff2"', $local, 'and the heading font: a late one made page titles wrap twice');
    assert_contains('font-family:"Sora stand-in"', $local, 'a system font of the same width stands in until the file arrives');
    assert_not_contains('fonts.googleapis.com', $local, 'nothing is asked of Google');

    $mixed = App\Services\BrandStyle::fontLinks(['body_font' => 'Inter', 'body_weight' => '400', 'heading_font' => 'Sora', 'heading_weight' => '800']);
    assert_contains('family=Sora:wght@800', $mixed, 'a weight with no local file still loads from Google');
    assert_contains('/assets/fonts/inter-latin.woff2', $mixed);

    $google = App\Services\BrandStyle::fontLinks(['body_font' => 'Lora', 'body_weight' => '400', 'heading_font' => 'Lora', 'heading_weight' => '700']);
    assert_contains('fonts.googleapis.com/css2?family=Lora', $google);
    assert_not_contains('@font-face', $google);
});

test('a long gallery shows its first photos and offers the rest', function () use ($render): void {
    $images = array_map(static fn (int $i) => ['image' => "/assets/img/$i.jpg", 'alt' => "Photo $i", 'caption' => "Part $i", 'group' => ''], range(1, 8));
    $html = $render('automotive_gallery', ['images' => $images, 'show_first' => '6']);
    assert_contains('data-mfg-first="6"', $html);
    assert_contains('<p class="mfg-more" hidden>', $html, 'the button appears only when the script can work it');
    assert_same(8, substr_count($html, '<figure>'), 'without the script every photo shows');
    assert_not_contains('data-mfg-first', $render('automotive_gallery', ['images' => $images]), 'all photos unless set');
    assert_not_contains('data-mfg-first', $render('automotive_gallery', ['images' => array_slice($images, 0, 6), 'show_first' => '6']), 'no button when there is nothing more to show');
});
