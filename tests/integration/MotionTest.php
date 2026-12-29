<?php

declare(strict_types=1);

use App\Builder\Layout;
use App\Builder\Renderer;
use App\Cms\Ui;
use App\Core\DB;
use App\Services\Forms;
use App\Services\Settings;

/** Render one element (widget or block.*) the way the site, or the editor, does. */
$renderOne = static function (string $type, array $settings, bool $editor = false): string {
    $layout = Layout::normalize(['elements' => [['type' => 'container', 'children' => [['type' => $type, 'settings' => $settings]]]]]);
    return Renderer::render($layout, ['editor' => $editor])['html'];
};

test('headline motion keeps the headline text intact, escaped and written once', function (): void {
    $plain = Ui::motionHeading('Parts & <precision> made', false);
    assert_same('Parts &amp; &lt;precision&gt; made', $plain, 'no motion: just the escaped text');

    $words = Ui::motionHeading('Parts & precision made', true);
    assert_same(4, substr_count($words, 'class="rw-i"'), 'one mask per word');
    assert_contains('style="--i:3"', $words);
    assert_same('Parts &amp; precision made', strip_tags($words), 'the text is unchanged once the tags are removed');

    $moving = Ui::motionHeading('Decorative and precision components', true, 'precision');
    assert_same(1, substr_count(strip_tags($moving), 'precision'), 'the phrase is written once');
    assert_contains('<span class="hm">precision</span>', $moving, 'the phrase is highlighted, not scrolled');
    assert_not_contains('hm-track', $moving, 'no scrolling copy: it was cut off mid-word and could not be paused');
    assert_same('Decorative and precision components', strip_tags($moving));

    $phrase = Ui::motionHeading('Made in India since 2003', false, 'India since');
    assert_same(1, substr_count($phrase, 'class="hm"'), 'a phrase of several words is highlighted as one');

    $missing = Ui::motionHeading('Decorative components', true, 'precision');
    assert_not_contains('class="hm"', $missing, 'a moving word that is not in the headline is ignored');
    assert_same('Decorative components', strip_tags($missing));
});

test('the hero block uses headline motion only when it is asked for', function () use ($renderOne): void {
    $on = $renderOne('block.hero', ['layout' => 'content', 'heading' => 'Built with precision', 'heading_motion' => 'words', 'moving_word' => 'precision']);
    assert_contains('class="hero-title" data-reveal', $on);
    assert_contains('class="hm"', $on);

    $off = $renderOne('block.hero', ['layout' => 'content', 'heading' => 'Built with precision']);
    assert_not_contains('data-reveal', $off);
    assert_not_contains('class="rw', $off);
    assert_contains('>Built with precision</', $off);
});

test('the spotlight feature grid shows every item without JavaScript; other styles are unchanged', function () use ($renderOne): void {
    $items = [
        ['icon' => 'box', 'title' => 'First partner', 'text' => 'What the first brings.', 'link_label' => '', 'link_url' => ''],
        ['icon' => '', 'title' => 'Second partner', 'text' => 'What the second brings.', 'link_label' => '', 'link_url' => ''],
    ];
    $spot = $renderOne('block.featureGrid', ['heading' => 'Partners', 'style' => 'spotlight', 'items' => $items]);
    assert_contains('data-spotlight style="--n:2"', $spot);
    assert_same(2, substr_count($spot, 'class="spot-title"'));
    assert_same(2, substr_count($spot, 'class="spot-body"'));
    assert_contains('What the second brings.', $spot);
    assert_not_contains('<button', $spot, 'the buttons are added by script, so nothing is clickable that does nothing');

    $cards = $renderOne('block.featureGrid', ['heading' => 'Partners', 'style' => 'cards', 'items' => $items]);
    assert_contains('features style-cards', $cards);
    assert_not_contains('data-spotlight', $cards);
});

test('timeline scroll highlighting and the large-list explorer are opt-in settings', function () use ($renderOne): void {
    $t = bin2hex(random_bytes(4));
    $ms = DB::insert('milestones', ['slug' => 'motion-' . $t, 'year' => 2001, 'title' => 'Opened ' . $t, 'status' => 'PUBLISHED', 'verified' => 1]);

    $plain = $renderOne('company_timeline', ['items' => [$ms], 'heading' => 'Milestones']);
    assert_not_contains('is-scroll', $plain);
    assert_not_contains('data-mfg-scroll', $plain);

    $scroll = $renderOne('company_timeline', ['items' => [$ms], 'heading' => 'Milestones', 'layout' => 'line', 'scroll_highlight' => true]);
    assert_contains('mfg-timeline is-line is-scroll has-head" data-mfg-scroll', $scroll);
    $editor = $renderOne('company_timeline', ['items' => [$ms], 'heading' => 'Milestones', 'scroll_highlight' => true], true);
    assert_not_contains('data-mfg-scroll', $editor, 'the editor shows every milestone at full strength');
    $noHead = $renderOne('company_timeline', ['items' => [$ms], 'heading' => '', 'scroll_highlight' => true]);
    assert_not_contains('has-head', $noHead, 'without a heading the milestones keep the full width');

    $cap = DB::insert('capabilities', ['name' => 'Etching ' . $t, 'slug' => 'etch-' . $t, 'lifecycle' => 'CURRENT', 'status' => 'PUBLISHED']);
    assert_contains('mfg-explorer is-list', $renderOne('capabilities_explorer', ['items' => [$cap], 'nav_style' => 'list']));
    assert_not_contains('is-list', $renderOne('capabilities_explorer', ['items' => [$cap]]));
});

test('smooth scrolling is off by default and marks the page when switched on', function (): void {
    assert_false((bool) Settings::get('website', 'smooth_scroll'));
    assert_not_contains('data-smooth-scroll', dispatch(fake_request('GET', '/'))->body);
    try {
        Settings::save('website', ['smooth_scroll' => true], true);
        Settings::flush();
        $html = dispatch(fake_request('GET', '/'))->body;
        assert_true((bool) preg_match('/<html[^>]* data-smooth-scroll>/', $html), 'the attribute sits on <html>, where site.js looks for it');
    } finally {
        Settings::save('website', ['smooth_scroll' => false], true);
        Settings::flush();
    }
});

test('the accordion feature grid shows every item without JavaScript, numbered, each panel named by its title', function () use ($renderOne): void {
    $items = [
        ['icon' => 'sun', 'title' => 'Light & sound', 'text' => 'Light guides.', 'link_label' => 'More', 'link_url' => '/solutions'],
        ['icon' => '', 'title' => 'Laser peeling', 'text' => 'Painted parts peeled by laser.', 'link_label' => '', 'link_url' => ''],
    ];
    $acc = $renderOne('block.featureGrid', ['heading' => 'Areas', 'style' => 'accordion', 'items' => $items]);
    assert_contains('class="accordion-list" data-accordion', $acc);
    assert_same(2, substr_count($acc, 'class="acc-item"'));
    assert_contains('<span class="acc-num" aria-hidden="true">02</span>', $acc);
    assert_contains('Light &amp; sound', $acc, 'titles are escaped');
    assert_contains('Painted parts peeled by laser.', $acc, 'every item is in the page');
    assert_true((bool) preg_match('/id="(acc-[0-9a-f]+)-t0".*role="region" aria-labelledby="\1-t0"/s', $acc), 'each panel is labelled by its title');
    assert_not_contains('<button', $acc, 'the buttons are added by script');
    assert_not_contains('data-spotlight', $acc);
});

test('media cards open with the item photo, or its icon large; a grid without photos gets a short icon band', function () use ($renderOne): void {
    $items = [
        ['icon' => 'grid', 'title' => 'Speaker grill', 'text' => 'Etched.', 'link_label' => 'How it is made', 'link_url' => '/manufacturing-processes', 'image' => '/media/grill.jpg', 'image_alt' => 'Etched speaker grill'],
        ['icon' => 'square', 'title' => 'Window garnish', 'text' => 'Stainless steel.', 'link_label' => '', 'link_url' => ''],
    ];
    $html = $renderOne('block.featureGrid', ['heading' => 'Parts', 'style' => 'media', 'media_fit' => 'cover', 'items' => $items]);
    assert_contains('features style-media fit-cover"', $html, 'the photo fit is applied to the grid');
    assert_contains('alt="Etched speaker grill"', $html, 'the photo carries its description');
    assert_contains('class="feature-media is-icon"', $html, 'an item without a photo shows its icon');
    assert_contains('class="text-link stretched"', $html, 'the whole card is the link');
    assert_not_contains('no-photos', $html);

    $icons = $renderOne('block.featureGrid', ['heading' => 'Lighting', 'style' => 'media', 'items' => [$items[1]]]);
    assert_contains('features style-media no-photos"', $icons, 'a grid with no photos is marked');
    assert_not_contains('fit-cover', $icons, 'whole parts are shown by default');
});

test('a hero with more slides becomes a slideshow; without them its markup is unchanged', function () use ($renderOne): void {
    $hero = ['layout' => 'contentImage', 'heading' => 'Precision parts', 'image' => '/assets/img/a.jpg', 'image_alt' => 'Plant'];
    $plain = $renderOne('block.hero', $hero);
    assert_not_contains('hero-slider', $plain);
    assert_not_contains('hero-slide', $plain);

    $slides = [
        ['heading' => 'Grills & guards', 'text' => 'Etched', 'link_label' => 'Products', 'link_url' => '/products', 'image' => '/assets/img/b.jpg', 'image_alt' => 'Etched grill'],
        ['heading' => 'No picture', 'image' => ''],
    ];
    $html = $renderOne('block.hero', $hero + ['slides' => $slides, 'slide_seconds' => '8']);
    assert_contains('data-hero-slider data-autoplay="8000"', $html);
    assert_same(2, substr_count($html, 'class="hero hero-slide'), 'a slide without an image is left out');
    assert_same(1, substr_count($html, '<h1'), 'one h1: the other slides use h2');
    assert_contains('Grills &amp; guards', $html);
    assert_contains('alt="Etched grill"', $html);
    assert_contains('aria-label="Slide 2 of 2"', $html);
    assert_contains('class="hero-controls" hidden', $html, 'the controls appear only when the script can work them');

    assert_not_contains('hero-clear', $html);
    $clear = $renderOne('block.hero', $hero + ['slides' => $slides, 'look' => 'clear']);
    assert_same(2, substr_count($clear, ' hero-clear'), 'the clear look covers every slide');
    assert_not_contains('hero-whole', $clear);
    assert_same(1, substr_count($renderOne('block.hero', $hero + ['slides' => $slides, 'photo_fit' => 'slides']), ' hero-whole'), 'whole parts on the extra slides only');
    assert_same(2, substr_count($renderOne('block.hero', $hero + ['slides' => $slides, 'photo_fit' => 'all', 'photo_height' => 'medium']), ' hero-whole'), 'or on every slide');

    $text = $renderOne('block.hero', ['layout' => 'content', 'slides' => $slides, 'look' => 'clear'] + $hero);
    assert_not_contains('hero-clear', $text, 'a hero without a photo has no clear look');
    assert_not_contains('hero-slider', $text, 'only the text + image layout has slides');
});

test('an enquiry button under each product opens its form in a dialog and names the product', function () use ($renderOne): void {
    $id = DB::insert('forms', ['name' => 'Part enquiry', 'slug' => 'part-enquiry', 'submit_label' => 'Send', 'success_message' => 'Thanks', 'is_active' => 1, 'creates_lead' => 1, 'lead_source' => 'Website Form', 'design' => []]);
    Forms::clearCache();
    $items = [['icon' => 'grid', 'title' => 'Grill "A" & guard', 'text' => '', 'link_label' => 'How it is made', 'link_url' => '/made', 'image' => '', 'image_alt' => ''], ['icon' => 'grid', 'title' => 'Garnish', 'text' => '', 'link_label' => '', 'link_url' => '', 'image' => '', 'image_alt' => '']];
    $button = 'data-cta-form="part-enquiry"';
    foreach (['cards', 'media', 'bordered', 'accordion', 'spotlight'] as $style) {
        $html = $renderOne('block.featureGrid', ['style' => $style, 'items' => $items, 'enquiry_label' => 'Enquire now', 'enquiry_form' => 'part-enquiry']);
        assert_same(2, substr_count($html, $button), "$style: one button per card");
        assert_contains('data-cta-location="Grill &quot;A&quot; &amp; guard"', $html, 'the product goes with the lead, escaped');
        assert_contains('href="/made"', $html, 'the card keeps its own link');
    }
    assert_not_contains('data-cta-form', $renderOne('block.featureGrid', ['items' => $items]), 'no button unless one is set');
    assert_not_contains('data-cta-form', $renderOne('block.featureGrid', ['items' => $items, 'enquiry_label' => 'Enquire now', 'enquiry_form' => 'missing']), 'no dead button when the form is gone');

    $gallery = $renderOne('automotive_gallery', ['images' => [['image' => '/assets/img/a.jpg', 'alt' => 'Etched grill', 'caption' => 'Speaker grill', 'group' => '']], 'enquiry_label' => 'Enquire now', 'enquiry_form' => 'part-enquiry']);
    assert_same(1, substr_count($gallery, $button));
    assert_contains('data-cta-about="Speaker grill"', $gallery);

    $hero = $renderOne('block.hero', ['layout' => 'contentImage', 'heading' => 'Parts', 'image' => '/assets/img/a.jpg', 'slides' => [['heading' => 'Mirror covers', 'image' => '/assets/img/b.jpg', 'link_label' => 'Enquire now', 'link_url' => '#form-part-enquiry']]]);
    assert_contains('data-cta-about="Mirror covers"', $hero, 'a "#form-NAME" link opens the form and names the slide');
    DB::delete('form_fields', ['form_id' => $id]);
    DB::delete('forms', ['id' => $id]);
    Forms::clearCache();
});
