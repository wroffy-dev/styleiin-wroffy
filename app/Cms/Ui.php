<?php

declare(strict_types=1);

namespace App\Cms;

use App\Core\DB;
use App\Core\Sanitizer;
use App\Services\Countries;
use App\Services\Forms;
use App\Services\Money;

/** Small render helpers shared by block templates. */
final class Ui
{
    /** Per page: the one image that loads with high priority has been given out. */
    private static bool $priorityTaken = false;

    /** @var array<string, array{0:int,1:int}|null> Media sizes by storage key, for this page. */
    private static array $sizes = [];

    /** Called at the start of every request (Kernel::handle). */
    public static function resetPage(): void
    {
        self::$priorityTaken = false;
        self::$sizes = [];
    }

    /** A link target for the current market: "/contact" → "/ae/contact". */
    public static function href(string $url): string
    {
        $url = Sanitizer::url($url);
        if ($url === '') {
            return '';
        }
        if (str_starts_with($url, '/')) {
            return Countries::href(null, $url);
        }
        return $url;
    }

    /**
     * A button. "#popup-12" opens popup 12; "#form" opens the section's form;
     * "#form-contact" opens the form "contact" in a dialog ($about: what the enquiry
     * is about); anything else is an ordinary link.
     */
    public static function button(string $label, string $url, string $variant = 'primary', string $extra = '', string $about = ''): string
    {
        $label = trim($label);
        if ($label === '') {
            return '';
        }
        if (preg_match('/^#form-([a-z0-9-]+)$/', trim($url), $m)) {
            return self::enquiryButton($label, $m[1], $about, 'btn-' . $variant . ($extra ? ' ' . $extra : ''));
        }
        $href = self::href($url) ?: '#';
        $attrs = '';
        if (preg_match('/^#popup-(\d+)$/', $href, $m)) {
            $attrs = ' data-popup-open="' . (int) $m[1] . '"';
        }
        $external = preg_match('#^https?://#i', $href) && !str_starts_with($href, base_url());
        return '<a class="btn btn-' . e($variant) . ($extra ? ' ' . e($extra) : '') . '" href="' . e($href) . '"' . $attrs
            . ($external ? ' target="_blank" rel="noopener"' : '') . '>' . e($label) . '</a>';
    }

    /**
     * A button that opens a form in the page's dialog (site.js). $about, such as a
     * product's name, heads the dialog and is stored with the lead as its placement.
     * Nothing without a label, or when the form is missing or switched off.
     */
    public static function enquiryButton(string $label, string $formSlug, string $about = '', string $class = 'btn-secondary btn-sm'): string
    {
        $label = trim($label);
        if ($label === '' || !Forms::bySlug($formSlug)) {
            return '';
        }
        $about = mb_substr(trim($about), 0, 160);
        return '<button class="btn ' . e($class) . '" type="button" aria-haspopup="dialog" data-cta-form="' . e($formSlug) . '" data-cta-label="' . e($label) . '"'
            . ' data-cta-location="' . e($about) . '" data-cta-about="' . e($about) . '">' . e($label)
            . ($about !== '' ? '<span class="sr-only">: ' . e($about) . '</span>' : '') . '</button>';
    }

    /** @param array<string,mixed> $c */
    public static function buttons(array $c, string $class = 'btn-row'): string
    {
        $html = self::button((string) ($c['primary_label'] ?? ''), (string) ($c['primary_url'] ?? ''), 'primary', 'btn-lg', (string) ($c['heading'] ?? ''))
            . self::button((string) ($c['secondary_label'] ?? ''), (string) ($c['secondary_url'] ?? ''), 'secondary', 'btn-lg', (string) ($c['heading'] ?? ''));
        return $html === '' ? '' : '<div class="' . e($class) . '">' . $html . '</div>';
    }

    /** Eyebrow + heading + intro, the common section header. */
    public static function head(array $c, string $h = 'h2', string $align = 'center'): string
    {
        $eyebrow = trim((string) ($c['eyebrow'] ?? ''));
        $heading = trim((string) ($c['heading'] ?? ''));
        $sub = trim((string) ($c['subheading'] ?? ''));
        if ($eyebrow === '' && $heading === '' && $sub === '') {
            return '';
        }
        $tag = in_array($h, ['h1', 'h2', 'h3'], true) ? $h : 'h2';
        return '<header class="section-head align-' . e($align) . '">'
            . ($eyebrow !== '' ? '<p class="eyebrow">' . e($eyebrow) . '</p>' : '')
            . ($heading !== '' ? "<$tag class=\"section-title\">" . e($heading) . "</$tag>" : '')
            . ($sub !== '' ? '<p class="section-intro">' . nl2br(e($sub)) . '</p>' : '')
            . '</header>';
    }

    /**
     * Escaped headline HTML with optional motion: each word in its own mask for a
     * word-by-word reveal, and/or one phrase shown in the brand colour. The phrase
     * stays still: a word that kept scrolling was cut off mid-word and could not be
     * paused (WCAG 2.2.2). The text stays the plain headline for screen readers.
     */
    public static function motionHeading(string $text, bool $reveal, string $moving = ''): string
    {
        $moving = trim($moving);
        $at = $moving === '' ? false : mb_strpos($text, $moving);
        $parts = $at === false
            ? [[$text, false]]
            : [[mb_substr($text, 0, $at), false], [$moving, true], [mb_substr($text, $at + mb_strlen($moving)), false]];
        $units = []; // [is a space, html]
        foreach ($parts as [$chunk, $isMoving]) {
            if ($isMoving) {
                $word = e($chunk);
                $units[] = [false, '<span class="hm">' . $word . '</span>'];
                continue;
            }
            foreach (preg_split('/(\s+)/u', $chunk, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
                $units[] = [trim($piece) === '', e($piece)];
            }
        }
        $html = '';
        $i = 0;
        foreach ($units as [$isSpace, $piece]) {
            if ($isSpace) {
                $html .= ' ';
            } else {
                $html .= $reveal ? '<span class="rw"><span class="rw-i" style="--i:' . $i++ . '">' . $piece . '</span></span>' : $piece;
            }
        }
        return $html;
    }

    public static function img(string $src, string $alt = '', string $class = '', bool $lazy = true, string $extra = ''): string
    {
        $src = Sanitizer::url($src, true);
        if ($src === '') {
            return '';
        }
        // The browser reserves the space before the file arrives (no layout shift); CSS still sizes the picture.
        $size = str_contains($extra, 'width=') ? null : self::mediaSize($src);
        $dims = $size ? ' width="' . $size[0] . '" height="' . $size[1] . '"' : '';
        // Smaller WebP copies of a library photo (ImageVariants): the browser picks the one that fits.
        // A lazy picture is measured where it lands (sizes=auto); the eager one is the full-width hero.
        $srcset = '';
        if ($size && !str_contains($extra, 'srcset=')) {
            $key = rawurldecode(substr((string) strtok($src, '?#'), 7));
            $copies = \App\Services\ImageVariants::existing($key, $size[0], $size[1]);
            if ($copies !== []) {
                $prefix = substr($src, 0, 7);
                $srcset = ' srcset="' . e(implode(', ', array_map(static fn (array $c) => $prefix . $c[1] . ' ' . $c[0] . 'w', $copies))) . '"'
                    . (str_contains($extra, 'sizes=') ? '' : ' sizes="' . ($lazy ? 'auto, (max-width: 900px) 100vw, 60vw' : '100vw') . '"');
            }
        }
        if ($lazy) {
            $load = ' loading="lazy" decoding="async"';
        } else {
            // Only the first image above the fold gets high priority: several would compete with each other.
            $load = self::$priorityTaken ? '' : ' fetchpriority="high"';
            self::$priorityTaken = true;
        }
        return '<img src="' . e($src) . '" alt="' . e($alt) . '"' . ($class ? ' class="' . e($class) . '"' : '')
            . $dims . $srcset . $load . $extra . '>';
    }

    /** @return array{0:int,1:int}|null Width and height of an image from the media library, by its /media/ URL. */
    private static function mediaSize(string $src): ?array
    {
        if (!str_starts_with($src, '/media/')) {
            return null;
        }
        $key = rawurldecode(substr((string) strtok($src, '?#'), 7));
        if (!array_key_exists($key, self::$sizes)) {
            try {
                $row = DB::first('SELECT width, height FROM media WHERE storage_key = ?', [$key]);
            } catch (\Throwable) {
                $row = null;
            }
            $w = (int) ($row['width'] ?? 0);
            $h = (int) ($row['height'] ?? 0);
            self::$sizes[$key] = $w > 0 && $h > 0 ? [$w, $h] : null;
        }
        return self::$sizes[$key];
    }

    /** False in showcase mode (Products → Settings): products are presented, never priced. */
    public static function showPrices(): bool
    {
        return !\App\Services\Settings::get('product', 'showcase_mode', false);
    }

    /** Price line for a product card / page. */
    public static function price(array $p, string $period): array
    {
        $amount = $period === 'monthly' ? $p['monthly_price'] : ($p['annual_price'] ?? $p['monthly_price']);
        if ($amount === null || $amount === '') {
            return ['amount' => '', 'note' => (string) ($p['price_suffix'] ?: 'Contact us for pricing')];
        }
        return [
            'amount' => Money::format($amount, (string) $p['symbol'], (string) $p['currency']),
            'note' => trim((string) ($p['price_suffix'] ?? '') . ($period === 'annual' && $p['annual_price'] !== null ? ', billed annually' : '')),
        ];
    }

    /** "yes" / "no" / "partial" become icons in comparison cells. */
    public static function cell(string $value): string
    {
        $v = strtolower(trim($value));
        return match ($v) {
            'yes', 'y', '✓', 'true', 'included' => '<span class="cell-yes" aria-label="Included">' . Icons::svg('check', 'icon', 18) . '</span>',
            'no', 'n', '✗', 'x', 'false', '-', '—' => '<span class="cell-no" aria-label="Not included">' . Icons::svg('x', 'icon', 18) . '</span>',
            'partial', 'limited' => '<span class="cell-partial">Limited</span>',
            '' => '<span class="cell-empty">—</span>',
            default => e($value),
        };
    }

    /** YouTube / Vimeo embed URL (privacy-enhanced), or ''. */
    public static function videoEmbed(string $url): string
    {
        if (preg_match('~(?:youtube\.com/(?:watch\?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $url, $m)) {
            return 'https://www.youtube-nocookie.com/embed/' . $m[1] . '?autoplay=1&rel=0';
        }
        if (preg_match('~vimeo\.com/(?:video/)?(\d{6,12})~', $url, $m)) {
            return 'https://player.vimeo.com/video/' . $m[1] . '?autoplay=1&dnt=1';
        }
        return '';
    }

    public static function youtubeThumb(string $url): string
    {
        return preg_match('~(?:youtube\.com/(?:watch\?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $url, $m)
            ? 'https://i.ytimg.com/vi/' . $m[1] . '/hqdefault.jpg' : '';
    }
}
