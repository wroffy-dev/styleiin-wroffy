<?php

declare(strict_types=1);

namespace App\Cms;

use App\Core\Sanitizer;

/**
 * The block registry.
 *
 * A block is a type key, a label, a group and a list of field descriptors.
 * The admin section editor is generated from the descriptors, saved content
 * is normalised against them (types coerced, lengths capped, rich text
 * sanitised, URLs checked, unknown keys dropped), and a renderer at
 * views/blocks/<type>.php draws it. Adding a block = a definition here plus
 * one template; the page builder needs no changes.
 *
 * Field descriptor: [name, type, label, default, options]
 *   types: text, textarea, richtext, number, bool, select, url, image, icon,
 *          color, length, form, magnet, products, category, brand,
 *          blogcategory, list (one item per line), repeater (options.fields)
 *   options: max, min, choices (value => label), help, showWhen [field => [values]]
 */
final class Blocks
{
    public const GROUPS = ['Content', 'Media', 'Products', 'Conversion', 'Social proof', 'Blog', 'Layout'];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $defs = null;

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::$defs ??= self::define();
    }

    public static function get(string $type): ?array
    {
        return self::all()[$type] ?? null;
    }

    public static function exists(string $type): bool
    {
        return isset(self::all()[$type]);
    }

    /** @return array<string, mixed> */
    public static function defaults(string $type): array
    {
        $def = self::get($type);
        if (!$def) {
            return [];
        }
        $out = [];
        foreach ($def['fields'] as $field) {
            $out[$field[0]] = self::fieldDefault($field);
        }
        return $out;
    }

    /**
     * Coerce raw input (a form post or stored JSON) into the block's shape.
     * Never throws: anything unusable falls back to the field's default, so
     * partial or stale content can never break a page.
     *
     * @return array<string, mixed>
     */
    public static function normalize(string $type, mixed $input): array
    {
        $def = self::get($type);
        if (!$def) {
            return [];
        }
        $input = is_array($input) ? $input : [];
        $out = [];
        foreach ($def['fields'] as $field) {
            $out[$field[0]] = self::normalizeField($field, $input[$field[0]] ?? null, array_key_exists($field[0], $input));
        }
        return $out;
    }

    /** @param array<int, mixed> $field */
    private static function fieldDefault(array $field): mixed
    {
        $default = $field[3] ?? null;
        return match ($field[1]) {
            'bool' => (bool) $default,
            'number' => is_numeric($default) ? $default + 0 : 0,
            'list', 'products' => is_array($default) ? $default : [],
            'repeater' => is_array($default) ? array_map(
                static fn ($item) => self::normalizeRepeaterItem($field[4]['fields'] ?? [], $item),
                $default
            ) : [],
            default => (string) ($default ?? ''),
        };
    }

    /** @param array<int, mixed> $field */
    private static function normalizeField(array $field, mixed $value, bool $present): mixed
    {
        [$name, $type] = $field;
        $opts = $field[4] ?? [];
        $max = (int) ($opts['max'] ?? 0);
        if (!$present) {
            return $type === 'bool' ? false : self::fieldDefault($field);
        }
        switch ($type) {
            case 'bool':
                return in_array($value, [true, 1, '1', 'on', 'true'], true);
            case 'number':
                if (!is_numeric($value)) {
                    return self::fieldDefault($field);
                }
                $n = $value + 0;
                if (isset($opts['min'])) $n = max($opts['min'], $n);
                if (isset($opts['max'])) $n = min($opts['max'], $n);
                return $n;
            case 'select':
                $choices = array_map('strval', array_keys($opts['choices'] ?? []));
                return in_array((string) $value, $choices, true) ? (string) $value : (string) ($field[3] ?? ($choices[0] ?? ''));
            case 'richtext':
                return Sanitizer::html(is_string($value) ? $value : '');
            case 'textarea':
                return Sanitizer::text(is_scalar($value) ? (string) $value : '', $max ?: 4000);
            case 'url':
            case 'image':
                return Sanitizer::url(is_string($value) ? $value : '', $type === 'image');
            case 'icon':
                return is_string($value) && isset(Icons::PATHS[$value]) ? $value : '';
            case 'color':
                return Sanitizer::color(is_string($value) ? $value : '');
            case 'length':
                return Sanitizer::length(is_string($value) ? $value : '');
            case 'list':
                if (is_string($value)) {
                    $value = preg_split('/\R/', $value) ?: [];
                }
                $items = [];
                foreach ((array) $value as $item) {
                    $line = Sanitizer::line(is_scalar($item) ? (string) $item : '', $max ?: 300);
                    if ($line !== '') {
                        $items[] = $line;
                    }
                }
                return array_slice($items, 0, 50);
            case 'products':
                $ids = is_string($value) ? explode(',', $value) : (array) $value;
                return array_slice(array_values(array_unique(array_filter(array_map('intval', $ids)))), 0, 24);
            case 'repeater':
                $items = [];
                foreach (array_values(is_array($value) ? $value : []) as $item) {
                    if (is_array($item)) {
                        $items[] = self::normalizeRepeaterItem($opts['fields'] ?? [], $item);
                    }
                }
                return array_slice($items, 0, (int) ($opts['limit'] ?? 50));
            default: // text, form, magnet, category, brand, blogcategory
                return Sanitizer::line(is_scalar($value) ? (string) $value : '', $max ?: 300);
        }
    }

    /** @param list<array<int,mixed>> $fields @return array<string, mixed> */
    private static function normalizeRepeaterItem(array $fields, mixed $item): array
    {
        $item = is_array($item) ? $item : [];
        $out = [];
        foreach ($fields as $f) {
            $out[$f[0]] = self::normalizeField($f, $item[$f[0]] ?? null, array_key_exists($f[0], $item));
        }
        return $out;
    }

    // --- definitions -------------------------------------------------------

    /** @return array<string, array<string, mixed>> */
    private static function define(): array
    {
        $align = ['align', 'select', 'Alignment', 'left', ['choices' => ['left' => 'Left', 'center' => 'Centre']]];
        $alignC = ['align', 'select', 'Alignment', 'center', ['choices' => ['left' => 'Left', 'center' => 'Centre']]];
        $eyebrow = ['eyebrow', 'text', 'Eyebrow', '', ['max' => 120, 'help' => 'Small label above the heading.']];
        $heading = static fn (string $default = '') => ['heading', 'text', 'Heading', $default, ['max' => 240]];
        $sub = ['subheading', 'textarea', 'Intro text', '', ['max' => 1000]];
        $cols = static fn (string $d = '3') => ['columns', 'select', 'Columns (desktop)', $d, ['choices' => ['1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5', '6' => '6']]];
        $buttons = [
            ['primary_label', 'text', 'Primary button label', '', ['max' => 60]],
            ['primary_url', 'url', 'Primary button link', '', ['help' => 'A path (/contact), a full URL, #popup-ID to open a popup, #form to scroll to the form, or #form-NAME to open that form in a dialog.']],
            ['secondary_label', 'text', 'Secondary button label', '', ['max' => 60]],
            ['secondary_url', 'url', 'Secondary button link', ''],
        ];
        $productSource = [
            ['source', 'select', 'Products to show', 'featured', ['choices' => [
                'featured' => 'Featured products', 'all' => 'All products', 'category' => 'By category',
                'brand' => 'By brand', 'manual' => 'Pick products',
            ]]],
            ['category', 'category', 'Category', '', ['showWhen' => ['source' => ['category']]]],
            ['brand', 'brand', 'Brand', '', ['showWhen' => ['source' => ['brand']]]],
            ['products', 'products', 'Products (in order)', [], ['showWhen' => ['source' => ['manual']]]],
            ['limit', 'number', 'Maximum products', 6, ['min' => 1, 'max' => 24]],
        ];

        return [
            'hero' => [
                'label' => 'Hero', 'group' => 'Content', 'icon' => 'sparkles',
                'description' => 'The opening section: headline, text, buttons, and an optional image or lead form.',
                'fields' => [
                    ['layout', 'select', 'Layout', 'contentImage', ['choices' => [
                        'content' => 'Text only', 'contentImage' => 'Text + image', 'contentForm' => 'Text + form',
                        'backgroundImage' => 'Text over background image',
                    ]]],
                    $eyebrow,
                    $heading('[Headline for this page]'),
                    ['heading_motion', 'select', 'Headline animation', '', ['choices' => ['' => 'None', 'words' => 'Reveal word by word']]],
                    ['moving_word', 'text', 'Highlighted word', '', ['max' => 60, 'help' => 'Optional. A word or short phrase from the headline, typed exactly as it appears there, shown in the brand colour.']],
                    ['description', 'textarea', 'Description', '[One or two sentences about this page. Replace before publishing.]', ['max' => 1200]],
                    ['bullets', 'list', 'Bullet points', [], ['help' => 'One per line.']],
                    ...$buttons,
                    ['image', 'image', 'Image', '', ['showWhen' => ['layout' => ['contentImage', 'backgroundImage']]]],
                    ['image_alt', 'text', 'Image alt text', '', ['max' => 200, 'showWhen' => ['layout' => ['contentImage']]]],
                    ['image_side', 'select', 'Image side', 'right', ['choices' => ['right' => 'Right', 'left' => 'Left'], 'showWhen' => ['layout' => ['contentImage']]]],
                    ['look', 'select', 'Text over the photo', '', ['choices' => ['' => 'Large headline, dark shade', 'clear' => 'Small headline, clear photo'], 'showWhen' => ['layout' => ['contentImage', 'backgroundImage']], 'help' => 'For a clear photo keep the headline to a few words, leave the description empty and use one button.']],
                    ['photo_height', 'select', 'Photo height', '', ['choices' => ['' => 'Fills the screen', 'medium' => 'Medium (inner pages)', 'low' => 'Low (inner pages)'], 'showWhen' => ['layout' => ['contentImage', 'backgroundImage']]]],
                    ['photo_fit', 'select', 'Photos', '', ['choices' => ['' => 'Fill the banner', 'slides' => 'Extra slides: whole part on a dark ground', 'all' => 'All slides: whole part on a dark ground'], 'showWhen' => ['layout' => ['contentImage']], 'help' => 'The whole-part choice is for products cut out on a dark ground, standing on the right.']],
                    ['split', 'select', 'Text column width', '50', ['choices' => ['40' => '40%', '45' => '45%', '50' => '50%', '55' => '55%', '60' => '60%', '65' => '65%'], 'showWhen' => ['layout' => ['contentImage', 'contentForm']]]],
                    ['slides', 'repeater', 'More slides', [], ['showWhen' => ['layout' => ['contentImage']], 'limit' => 8, 'help' => 'Optional. With slides the hero becomes a slideshow: the headline and image above come first, then these.', 'fields' => [
                        ['eyebrow', 'text', 'Small text above', '', ['max' => 80]],
                        ['heading', 'text', 'Headline', '', ['max' => 160]],
                        ['text', 'textarea', 'Text', '', ['max' => 400]],
                        ['link_label', 'text', 'Button label', '', ['max' => 60]],
                        ['link_url', 'url', 'Button link', ''],
                        ['image', 'image', 'Image', ''],
                        ['image_alt', 'text', 'Image alt text', '', ['max' => 200]],
                    ]]],
                    ['slide_seconds', 'select', 'Seconds per slide', '6', ['choices' => ['0' => 'Do not move by itself', '4' => '4', '6' => '6', '8' => '8', '10' => '10'], 'showWhen' => ['layout' => ['contentImage']]]],
                    ['form_slug', 'form', 'Form', '', ['showWhen' => ['layout' => ['contentForm']]]],
                    ['form_heading', 'text', 'Form heading', 'Get a quote', ['max' => 160, 'showWhen' => ['layout' => ['contentForm']]]],
                    ['form_description', 'textarea', 'Form description', '', ['max' => 400, 'showWhen' => ['layout' => ['contentForm']]]],
                    ['cta_location', 'text', 'Lead attribution label', 'Hero', ['max' => 120, 'help' => 'Recorded on every lead from this form, so you can see which placement converted.']],
                    ['badges', 'repeater', 'Trust badges', [], ['fields' => [
                        ['icon', 'icon', 'Icon', 'check'],
                        ['label', 'text', 'Label', '', ['max' => 80]],
                    ], 'limit' => 6]],
                    $align,
                ],
            ],
            'headingText' => [
                'label' => 'Heading & text', 'group' => 'Content', 'icon' => 'type',
                'description' => 'A heading, a paragraph of rich text and optional buttons.',
                'fields' => [$eyebrow, $heading('Section heading'), ['body', 'richtext', 'Text', '<p>[Text for this section.]</p>'], ...$buttons, $alignC],
            ],
            'richText' => [
                'label' => 'Rich text', 'group' => 'Content', 'icon' => 'file-text',
                'description' => 'Free-form formatted text: headings, lists, links, tables, images.',
                'fields' => [
                    ['body', 'richtext', 'Content', '<h2>Heading</h2><p>Your content.</p>'],
                    ['max_width', 'select', 'Text width', 'normal', ['choices' => ['narrow' => 'Narrow (reading)', 'normal' => 'Normal', 'wide' => 'Full container']]],
                ],
            ],
            'featureGrid' => [
                'label' => 'Feature grid', 'group' => 'Content', 'icon' => 'grid',
                'description' => 'Features or benefits in a grid, each with an icon, title and text.',
                'fields' => [
                    $eyebrow, $heading('[Section heading]'), $sub, $cols('3'),
                    ['style', 'select', 'Card style', 'cards', ['choices' => ['cards' => 'Cards', 'bordered' => 'Bordered', 'plain' => 'Plain', 'spotlight' => 'Spotlight list (one item at a time)', 'accordion' => 'Accordion (one item open at a time)', 'media' => 'Media cards (photo, or a large icon)']]],
                    ['items', 'repeater', 'Features', [
                        ['icon' => 'check', 'title' => '[Point one]', 'text' => '[A sentence about it.]', 'link_label' => '', 'link_url' => ''],
                        ['icon' => 'check', 'title' => '[Point two]', 'text' => '[A sentence about it.]', 'link_label' => '', 'link_url' => ''],
                        ['icon' => 'check', 'title' => '[Point three]', 'text' => '[A sentence about it.]', 'link_label' => '', 'link_url' => ''],
                    ], ['fields' => [
                        ['icon', 'icon', 'Icon', 'check'],
                        ['title', 'text', 'Title', '', ['max' => 160]],
                        ['text', 'textarea', 'Text', '', ['max' => 600]],
                        ['link_label', 'text', 'Link label', '', ['max' => 60]],
                        ['link_url', 'url', 'Link', ''],
                        ['image', 'image', 'Photo', '', ['help' => 'Media cards only. Without a photo the card shows its icon large.']],
                        ['image_alt', 'text', 'Photo description', '', ['max' => 200]],
                    ]]],
                    ['media_fit', 'select', 'Media cards: photos', 'contain', ['choices' => ['contain' => 'Show the whole part (cut-outs on white)', 'cover' => 'Fill the panel (photos taken in place)'], 'showWhen' => ['style' => ['media']]]],
                    ['enquiry_label', 'text', 'Enquiry button on each card', '', ['max' => 40, 'help' => 'Optional, e.g. "Enquire now". It opens the form below in a dialog; the card\'s title is stored with the enquiry.']],
                    ['enquiry_form', 'form', 'Enquiry button: form', ''],
                    ['more_label', 'text', 'Link below the grid', '', ['max' => 60, 'help' => 'Optional. One link for the whole grid, e.g. "All products", instead of a link on a single card.']],
                    ['more_url', 'url', 'Link below the grid: address', ''],
                    $alignC,
                ],
            ],
            'iconCards' => [
                'label' => 'Icon cards', 'group' => 'Content', 'icon' => 'layout',
                'description' => 'Centred cards with a large icon — services, use cases, highlights.',
                'fields' => [
                    $eyebrow, $heading('[Section heading]'), $sub, $cols('4'),
                    ['icon_style', 'select', 'Icon style', 'circle', ['choices' => ['circle' => 'Circle', 'square' => 'Rounded square', 'none' => 'Icon only']]],
                    ['items', 'repeater', 'Cards', [
                        ['icon' => 'star', 'title' => '[Card title]', 'text' => '[A sentence about it.]'],
                        ['icon' => 'star', 'title' => '[Card title]', 'text' => '[A sentence about it.]'],
                        ['icon' => 'star', 'title' => '[Card title]', 'text' => '[A sentence about it.]'],
                    ], ['fields' => [
                        ['icon', 'icon', 'Icon', 'star'],
                        ['title', 'text', 'Title', '', ['max' => 160]],
                        ['text', 'textarea', 'Text', '', ['max' => 600]],
                        ['link_url', 'url', 'Link (optional)', ''],
                    ]]],
                ],
            ],
            'imageCards' => [
                'label' => 'Image cards', 'group' => 'Media', 'icon' => 'image',
                'description' => 'Cards with an image, title, text and a link.',
                'fields' => [
                    $eyebrow, $heading('Explore'), $sub, $cols('3'),
                    ['ratio', 'select', 'Image shape', '16/9', ['choices' => ['16/9' => 'Wide 16:9', '4/3' => '4:3', '1/1' => 'Square', '3/4' => 'Portrait']]],
                    ['items', 'repeater', 'Cards', [], ['fields' => [
                        ['image', 'image', 'Image', ''],
                        ['image_alt', 'text', 'Alt text', '', ['max' => 200]],
                        ['title', 'text', 'Title', '', ['max' => 160]],
                        ['text', 'textarea', 'Text', '', ['max' => 600]],
                        ['link_label', 'text', 'Link label', 'Learn more', ['max' => 60]],
                        ['link_url', 'url', 'Link', ''],
                    ]]],
                ],
            ],
            'imageContent' => [
                'label' => 'Image + content', 'group' => 'Media', 'icon' => 'columns',
                'description' => 'Text beside an image, with optional bullets and buttons.',
                'fields' => [
                    $eyebrow, $heading('[Section heading]'),
                    ['body', 'richtext', 'Text', '<p>[A sentence or two about this. Replace before publishing.]</p>'],
                    ['bullets', 'list', 'Bullet points', []],
                    ['bullet_icon', 'icon', 'Bullet icon', 'check-circle'],
                    ['image', 'image', 'Image', ''],
                    ['image_alt', 'text', 'Image alt text', '', ['max' => 200]],
                    ['image_side', 'select', 'Image side', 'right', ['choices' => ['right' => 'Right', 'left' => 'Left']]],
                    ['image_rounded', 'bool', 'Rounded image corners', true],
                    ...$buttons,
                ],
            ],
            'listSection' => [
                'label' => 'Checklist', 'group' => 'Content', 'icon' => 'list',
                'description' => 'A list of points with icons, in one or more columns.',
                'fields' => [
                    $eyebrow, $heading('[Section heading]'), $sub,
                    ['columns', 'select', 'Columns', '2', ['choices' => ['1' => '1', '2' => '2', '3' => '3']]],
                    ['icon', 'icon', 'Icon', 'check-circle'],
                    ['items', 'list', 'Items', ['[First point]', '[Second point]', '[Third point]']],
                    $alignC,
                ],
            ],
            'cta' => [
                'label' => 'Call to action', 'group' => 'Conversion', 'icon' => 'megaphone',
                'description' => 'A strong closing message with buttons.',
                'fields' => [
                    ['style', 'select', 'Style', 'banner', ['choices' => ['banner' => 'Full-width banner', 'card' => 'Card', 'split' => 'Text left, buttons right']]],
                    $heading('[Closing headline]'),
                    ['text', 'textarea', 'Text', '[One sentence that leads to the button.]', ['max' => 800]],
                    ...$buttons,
                ],
            ],
            'faq' => [
                'label' => 'FAQ', 'group' => 'Content', 'icon' => 'help-circle',
                'description' => 'Questions and answers. Adds FAQPage structured data automatically.',
                'fields' => [
                    $eyebrow, $heading('Frequently asked questions'), $sub,
                    ['layout', 'select', 'Layout', 'accordion', ['choices' => ['accordion' => 'Accordion', 'two-column' => 'Two columns, open']]],
                    ['items', 'repeater', 'Questions', [
                        ['question' => '[Question]', 'answer' => '<p>[Answer. Replace before publishing.]</p>'],
                    ], ['fields' => [
                        ['question', 'text', 'Question', '', ['max' => 300]],
                        ['answer', 'richtext', 'Answer', ''],
                    ]]],
                    ['schema', 'bool', 'Add FAQ structured data', true],
                ],
            ],
            'stats' => [
                'label' => 'Statistics', 'group' => 'Social proof', 'icon' => 'trending-up',
                'description' => 'Big numbers with labels.',
                'fields' => [
                    $eyebrow, $heading(''), $sub, $cols('4'),
                    ['items', 'repeater', 'Numbers', [
                        ['value' => '700M+', 'label' => 'Registered users', 'text' => ''],
                        ['value' => '18M+', 'label' => 'Paying users', 'text' => ''],
                        ['value' => '575K+', 'label' => 'Business teams', 'text' => ''],
                        ['value' => '180+', 'label' => 'Countries', 'text' => ''],
                    ], ['fields' => [
                        ['value', 'text', 'Value', '', ['max' => 40]],
                        ['label', 'text', 'Label', '', ['max' => 120]],
                        ['text', 'textarea', 'Detail', '', ['max' => 300]],
                    ]]],
                ],
            ],
            'steps' => [
                'label' => 'Steps', 'group' => 'Content', 'icon' => 'navigation',
                'description' => 'A numbered process: how it works, onboarding, migration.',
                'fields' => [
                    $eyebrow, $heading('How it works'), $sub,
                    ['items', 'repeater', 'Steps', [
                        ['icon' => 'message', 'title' => '[Step one]', 'text' => '[What happens in this step.]'],
                        ['icon' => 'file-text', 'title' => '[Step two]', 'text' => '[What happens in this step.]'],
                        ['icon' => 'check-circle', 'title' => '[Step three]', 'text' => '[What happens in this step.]'],
                    ], ['fields' => [
                        ['icon', 'icon', 'Icon', ''],
                        ['title', 'text', 'Title', '', ['max' => 160]],
                        ['text', 'textarea', 'Text', '', ['max' => 600]],
                    ]]],
                ],
            ],
            'testimonials' => [
                'label' => 'Testimonials', 'group' => 'Social proof', 'icon' => 'quote',
                'description' => 'Customer quotes with name, role and rating.',
                'fields' => [
                    $eyebrow, $heading('[Section heading]'), $sub, $cols('3'),
                    // No sample quote: a testimonial must be a real, approved one.
                    ['items', 'repeater', 'Testimonials', [], ['fields' => [
                        ['quote', 'textarea', 'Quote', '', ['max' => 1000]],
                        ['name', 'text', 'Name', '', ['max' => 120]],
                        ['role', 'text', 'Role', '', ['max' => 120]],
                        ['company', 'text', 'Company', '', ['max' => 120]],
                        ['avatar', 'image', 'Photo', ''],
                        ['rating', 'number', 'Rating (0–5)', 5, ['min' => 0, 'max' => 5]],
                    ]]],
                ],
            ],
            'logoWall' => [
                'label' => 'Logo wall', 'group' => 'Social proof', 'icon' => 'award',
                'description' => 'Customer, partner or certification logos.',
                'fields' => [
                    $heading('[Section heading]'),
                    ['grayscale', 'bool', 'Show logos in greyscale', true],
                    ['items', 'repeater', 'Logos', [], ['fields' => [
                        ['image', 'image', 'Logo', ''],
                        ['alt', 'text', 'Name (alt text)', '', ['max' => 120]],
                        ['url', 'url', 'Link (optional)', ''],
                    ]]],
                ],
            ],
            'productGrid' => [
                'label' => 'Product cards', 'group' => 'Products', 'icon' => 'package',
                'description' => 'Pricing cards for products from the catalogue, with monthly/annual toggle.',
                'fields' => [
                    $eyebrow, $heading('[Section heading]'), $sub,
                    ...$productSource,
                    $cols('3'),
                    ['billing', 'select', 'Show price', 'annual', ['choices' => ['annual' => 'Annual (per month)', 'monthly' => 'Monthly', 'toggle' => 'Let visitors toggle']]],
                    ['show_features', 'bool', 'Show features', true],
                    ['feature_limit', 'number', 'Features per card', 6, ['min' => 0, 'max' => 20]],
                    ['highlight_featured', 'bool', 'Highlight featured products', true],
                ],
            ],
            'productTable' => [
                'label' => 'Product comparison', 'group' => 'Products', 'icon' => 'columns',
                'description' => 'Compare catalogue products side by side, from their specs and features.',
                'fields' => [
                    $eyebrow, $heading('[Section heading]'), $sub,
                    ...$productSource,
                    ['rows', 'list', 'Rows to compare', [], ['help' => 'Spec labels, one per line. "Price" and "Features" are always available.']],
                    ['show_price', 'bool', 'Show price row', true],
                ],
            ],
            'comparisonTable' => [
                'label' => 'Comparison table', 'group' => 'Content', 'icon' => 'columns',
                'description' => 'A fully manual comparison table: your own columns, rows and cell values.',
                'fields' => [
                    $eyebrow, $heading('[Section heading]'), $sub,
                    ['columns', 'repeater', 'Columns', [
                        ['name' => '[Column one]', 'subtitle' => '', 'price' => '', 'button_label' => '', 'button_url' => '', 'highlight' => false, 'badge' => ''],
                        ['name' => '[Column two]', 'subtitle' => '', 'price' => '', 'button_label' => '', 'button_url' => '', 'highlight' => false, 'badge' => ''],
                    ], ['fields' => [
                        ['name', 'text', 'Name', '', ['max' => 80]],
                        ['subtitle', 'text', 'Subtitle', '', ['max' => 120]],
                        ['price', 'text', 'Price', '', ['max' => 60]],
                        ['button_label', 'text', 'Button label', '', ['max' => 60]],
                        ['button_url', 'url', 'Button link', ''],
                        ['highlight', 'bool', 'Highlight this column', false],
                        ['badge', 'text', 'Badge', '', ['max' => 40]],
                    ], 'limit' => 6]],
                    ['rows', 'repeater', 'Rows', [
                        ['label' => '[Row]', 'is_group' => false, 'cells' => "[Value]\n[Value]", 'tooltip' => ''],
                    ], ['fields' => [
                        ['label', 'text', 'Feature', '', ['max' => 200]],
                        ['is_group', 'bool', 'This is a group heading', false],
                        ['cells', 'textarea', 'Values (one line per column)', '', ['max' => 2000, 'help' => 'Write yes / no / partial for icons, or any text.']],
                        ['tooltip', 'text', 'Tooltip', '', ['max' => 200]],
                    ], 'limit' => 80]],
                    ['sticky_header', 'bool', 'Sticky header row', true],
                    ['mobile', 'select', 'On phones', 'scroll', ['choices' => ['scroll' => 'Scroll sideways', 'cards' => 'Stack as cards']]],
                ],
            ],
            'formBlock' => [
                'label' => 'Form', 'group' => 'Conversion', 'icon' => 'inbox',
                'description' => 'Any form from Form management, with optional supporting text.',
                'fields' => [
                    $eyebrow, $heading('[Form heading]'),
                    ['text', 'textarea', 'Text', '', ['max' => 1000]],
                    ['form_slug', 'form', 'Form', 'contact'],
                    ['layout', 'select', 'Layout', 'split', ['choices' => ['split' => 'Text beside form', 'stacked' => 'Text above form', 'card' => 'Form in a centred card']]],
                    ['bullets', 'list', 'Bullet points', []],
                    ['bullet_style', 'select', 'Bullet icons', 'check', ['choices' => ['check' => 'Tick (for benefits)', 'contact' => 'Contact icons (phone, email or WhatsApp by how the line starts, otherwise an address pin)', 'none' => 'No icon']]],
                    ['cta_location', 'text', 'Lead attribution label', 'Form section', ['max' => 120]],
                ],
            ],
            'leadMagnet' => [
                'label' => 'Lead magnet', 'group' => 'Conversion', 'icon' => 'gift',
                'description' => 'Offer a download (guide, checklist, e-book) in exchange for details.',
                'fields' => [
                    ['magnet', 'magnet', 'Lead magnet', ''],
                    ['heading', 'text', 'Heading (blank = magnet title)', '', ['max' => 240]],
                    ['text', 'textarea', 'Text (blank = magnet description)', '', ['max' => 1000]],
                    ['image_side', 'select', 'Image side', 'left', ['choices' => ['left' => 'Left', 'right' => 'Right']]],
                ],
            ],
            'imageWidget' => [
                'label' => 'Image', 'group' => 'Media', 'icon' => 'image',
                'description' => 'A single image with caption, size, alignment and link.',
                'fields' => [
                    ['image', 'image', 'Image', ''],
                    ['alt', 'text', 'Alt text', '', ['max' => 200]],
                    ['caption', 'text', 'Caption', '', ['max' => 300]],
                    ['link', 'url', 'Link (optional)', ''],
                    ['width', 'length', 'Width', '', ['help' => 'e.g. 600px or 80%. Blank = full width.']],
                    ['align', 'select', 'Alignment', 'center', ['choices' => ['left' => 'Left', 'center' => 'Centre', 'right' => 'Right']]],
                    ['rounded', 'bool', 'Rounded corners', true],
                    ['shadow', 'bool', 'Shadow', false],
                ],
            ],
            'gallery' => [
                'label' => 'Image slider', 'group' => 'Media', 'icon' => 'layers',
                'description' => 'A slider or gallery of images with captions.',
                'fields' => [
                    $heading(''),
                    ['mode', 'select', 'Display', 'slider', ['choices' => ['slider' => 'Slider', 'grid' => 'Grid']]],
                    ['autoplay', 'bool', 'Autoplay', true],
                    ['interval', 'number', 'Seconds per slide', 5, ['min' => 2, 'max' => 20]],
                    ['items', 'repeater', 'Images', [], ['fields' => [
                        ['image', 'image', 'Image', ''],
                        ['alt', 'text', 'Alt text', '', ['max' => 200]],
                        ['caption', 'text', 'Caption', '', ['max' => 300]],
                        ['link', 'url', 'Link', ''],
                    ], 'limit' => 20]],
                ],
            ],
            'video' => [
                'label' => 'Video', 'group' => 'Media', 'icon' => 'video',
                'description' => 'A YouTube or Vimeo video, loaded only when played.',
                'fields' => [
                    $eyebrow, $heading(''), $sub,
                    ['url', 'url', 'YouTube or Vimeo URL', ''],
                    ['poster', 'image', 'Poster image (optional)', ''],
                    ['caption', 'text', 'Caption', '', ['max' => 300]],
                ],
            ],
            'latestPosts' => [
                'label' => 'Latest articles', 'group' => 'Blog', 'icon' => 'file-text',
                'description' => 'Recent blog posts, optionally from one category.',
                'fields' => [
                    $eyebrow, $heading('From the blog'), $sub,
                    ['category', 'blogcategory', 'Category (blank = all)', ''],
                    ['count', 'number', 'Number of posts', 3, ['min' => 1, 'max' => 12]],
                    $cols('3'),
                    ['show_excerpt', 'bool', 'Show excerpt', true],
                    ['link_label', 'text', '"View all" label', 'View all articles', ['max' => 60]],
                ],
            ],
            'contactDetails' => [
                'label' => 'Contact details', 'group' => 'Conversion', 'icon' => 'phone',
                'description' => "The market's phone, email, WhatsApp, address and hours.",
                'fields' => [
                    $heading('Get in touch'), $sub,
                    ['show_phone', 'bool', 'Phone', true],
                    ['show_email', 'bool', 'Email', true],
                    ['show_whatsapp', 'bool', 'WhatsApp', true],
                    ['show_address', 'bool', 'Address', true],
                    ['show_hours', 'bool', 'Business hours', true],
                    ['map_url', 'url', 'Map link (optional)', ''],
                ],
            ],
            'marquee' => [
                'label' => 'Scrolling strip', 'group' => 'Content', 'icon' => 'arrow-right',
                'description' => 'A thin strip of short points with icons that scrolls sideways. It pauses on hover and stays still for visitors who prefer less motion.',
                'fields' => [
                    ['label', 'text', 'Name for screen readers', 'Highlights', ['max' => 80, 'help' => 'Read out instead of the moving text, e.g. "Why choose us".']],
                    ['speed', 'select', 'Speed', 'normal', ['choices' => ['slow' => 'Slow', 'normal' => 'Normal', 'fast' => 'Fast']]],
                    ['items', 'repeater', 'Points', [
                        ['icon' => 'check', 'text' => '[Short point]'],
                        ['icon' => 'check', 'text' => '[Short point]'],
                        ['icon' => 'check', 'text' => '[Short point]'],
                    ], ['fields' => [
                        ['icon', 'icon', 'Icon', 'check'],
                        ['text', 'text', 'Text', '', ['max' => 80]],
                    ]]],
                ],
            ],
            'spacer' => [
                'label' => 'Spacer / divider', 'group' => 'Layout', 'icon' => 'minus',
                'description' => 'Vertical space, optionally with a line.',
                'fields' => [
                    ['height', 'length', 'Height', '48px'],
                    ['line', 'bool', 'Show a line', false],
                ],
            ],
        ];
    }

    /** @return array<string, list<array{type:string,label:string,description:string,icon:string}>> */
    public static function grouped(): array
    {
        $out = [];
        foreach (self::all() as $type => $def) {
            $out[$def['group']][] = ['type' => $type, 'label' => $def['label'], 'description' => $def['description'], 'icon' => $def['icon']];
        }
        return $out;
    }
}
