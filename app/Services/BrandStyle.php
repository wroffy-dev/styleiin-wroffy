<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Sanitizer;

/**
 * Turns the brand settings into CSS custom properties, so changing a colour
 * or font in the admin repaints the whole site on the next request — no build.
 * Every value printed here was validated as a colour or a length on save and
 * is validated again here.
 */
final class BrandStyle
{
    public const FONTS = [
        'Inter' => [300, 400, 500, 600, 700, 800], 'Roboto' => [300, 400, 500, 700, 900], 'Open Sans' => [300, 400, 500, 600, 700, 800],
        'Lato' => [300, 400, 700, 900], 'Poppins' => [300, 400, 500, 600, 700, 800], 'Montserrat' => [300, 400, 500, 600, 700, 800],
        'Nunito' => [300, 400, 600, 700, 800], 'Work Sans' => [300, 400, 500, 600, 700], 'DM Sans' => [400, 500, 700],
        'Manrope' => [300, 400, 500, 600, 700, 800], 'Plus Jakarta Sans' => [300, 400, 500, 600, 700, 800], 'Outfit' => [300, 400, 500, 600, 700],
        'Rubik' => [300, 400, 500, 600, 700], 'Source Sans 3' => [300, 400, 600, 700], 'IBM Plex Sans' => [300, 400, 500, 600, 700],
        'Raleway' => [300, 400, 500, 600, 700], 'Mulish' => [300, 400, 600, 700], 'Figtree' => [400, 500, 600, 700],
        'Lora' => [400, 500, 600, 700], 'Merriweather' => [300, 400, 700], 'Playfair Display' => [400, 500, 600, 700],
        'Libre Baskerville' => [400, 700], 'Noto Sans' => [300, 400, 500, 600, 700], 'Space Grotesk' => [300, 400, 500, 600, 700],
        'Inter Tight' => [300, 400, 500, 600, 700, 800], 'Sora' => [300, 400, 500, 600, 700, 800],
        'System UI' => [],
    ];

    /**
     * Fonts served from this site (public/assets/fonts, latin characters only): no request
     * to Google, so visitors' addresses are not shared and the page waits on one host
     * less. Each entry gives the file and the weights it covers (a variable font covers a
     * range). A font or weight not listed here still loads from Google Fonts.
     *
     * The last two are the stand-in shown until the file arrives: a system font, scaled to
     * the same width so that lines break in the same places and the page does not jump.
     */
    public const LOCAL_FONTS = [
        'Inter' => ['inter-latin.woff2', 100, 900, 'local("Arial"), local("ArialMT")', '107.4%'],
        'Manrope' => ['manrope-latin.woff2', 200, 800, 'local("Arial"), local("ArialMT")', '103.8%'],
        'Playfair Display' => ['playfair-display-latin-500.woff2', 500, 500, 'local("Georgia")', '101.7%'],
        'Inter Tight' => ['inter-tight-latin-700.woff2', 700, 700, 'local("Arial Bold"), local("Arial-BoldMT")', '96.8%'],
        'Sora' => ['sora-latin-600.woff2', 600, 600, 'local("Arial Bold"), local("Arial-BoldMT")', '108.8%'],
    ];

    /** The characters in the local files: Google Fonts' "latin" subset. */
    private const LATIN = 'U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD';

    public static function fontLinks(array $site): string
    {
        $families = self::fontFamilies($site);
        $local = '';
        $preload = '';
        foreach ($families as $font => $weights) {
            [$file, $min, $max, $standIn, $scale] = self::LOCAL_FONTS[$font] ?? ['', 0, 0, '', ''];
            $covered = $file !== '' && is_file(BASE_PATH . '/public/assets/fonts/' . $file)
                && min($weights) >= $min && max($weights) <= $max;
            if (!$covered) {
                continue;
            }
            $url = '/assets/fonts/' . $file;
            $local .= '@font-face{font-family:"' . $font . '";font-style:normal;font-weight:' . ($min === $max ? $min : $min . ' ' . $max)
                . ';font-display:swap;src:url(' . $url . ') format("woff2");unicode-range:' . self::LATIN . '}'
                . '@font-face{font-family:"' . $font . ' stand-in";src:' . $standIn . ';size-adjust:' . $scale . ($min === $max ? ';font-weight:' . $min : '') . '}';
            // Both are needed for the first paint. A heading font that came later made the page
            // jump: page titles wrapped differently in the stand-in font.
            if (in_array($font, [$site['body_font'], $site['heading_font']], true)) {
                $preload .= '<link rel="preload" href="' . e($url) . '" as="font" type="font/woff2" crossorigin>';
            }
            unset($families[$font]);
        }
        $html = $local === '' ? '' : $preload . '<style nonce="' . e(nonce()) . '">' . $local . '</style>';
        return $html . self::googleLinks($families);
    }

    /** @return array<string, list<int>> font family => weights the site uses */
    private static function fontFamilies(array $site): array
    {
        $families = [];
        foreach ([[$site['body_font'], [$site['body_weight'], '500', '600', '700']], [$site['heading_font'], [$site['heading_weight']]]] as [$font, $weights]) {
            if (!isset(self::FONTS[$font]) || self::FONTS[$font] === []) {
                continue;
            }
            $available = self::FONTS[$font];
            $want = array_values(array_unique(array_filter(array_map('intval', $weights), static fn ($w) => in_array($w, $available, true))));
            $families[$font] = array_values(array_unique(array_merge($families[$font] ?? [], $want ?: [400])));
        }
        return $families;
    }

    /** @param array<string, list<int>> $families */
    private static function googleLinks(array $families): string
    {
        if ($families === []) {
            return '';
        }
        $parts = [];
        foreach ($families as $font => $weights) {
            sort($weights);
            $parts[] = 'family=' . str_replace(' ', '+', $font) . ':wght@' . implode(';', $weights);
        }
        $href = 'https://fonts.googleapis.com/css2?' . implode('&', $parts) . '&display=swap';
        return '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
            . '<link rel="stylesheet" href="' . e($href) . '">';
    }

    public static function css(array $s): string
    {
        $font = static fn (string $f) => isset(self::FONTS[$f]) && $f !== 'System UI' ? '"' . $f . '", ' . (isset(self::LOCAL_FONTS[$f]) ? '"' . $f . ' stand-in", ' : '') : '';
        $stack = 'ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif';
        $vars = [
            '--brand' => self::color($s['color_primary'], '#0061FF'),
            '--brand-rgb' => self::rgb(self::color($s['color_primary'], '#0061FF')),
            '--secondary' => self::color($s['color_secondary'], '#0B1B34'),
            '--accent1' => self::color($s['color_accent1'], '#1AC1A5'),
            '--accent2' => self::color($s['color_accent2'], '#FF8A3D'),
            '--bg' => self::color($s['color_background'], '#FFFFFF'),
            '--text' => self::color($s['color_text'], '#0B1B34'),
            '--muted' => self::color($s['color_muted'], '#5B6B85'),
            '--border' => self::color($s['color_border'], '#E3E8F0'),
            '--font-body' => $font($s['body_font']) . $stack,
            '--font-heading' => $font($s['heading_font']) . $stack,
            '--weight-body' => (string) (int) $s['body_weight'] ?: '400',
            '--weight-heading' => (string) (int) $s['heading_weight'] ?: '700',
            '--font-size' => Sanitizer::length($s['base_font_size']) ?: '16px',
            '--lh-body' => self::number($s['body_line_height'], '1.6'),
            '--lh-heading' => self::number($s['heading_line_height'], '1.15'),
            '--container' => Sanitizer::length($s['container_width']) ?: '72rem',
            '--section-space' => Sanitizer::length($s['section_spacing']) ?: '5rem',
            '--section-space-m' => Sanitizer::length($s['section_spacing_mobile']) ?: '3rem',
            '--radius' => Sanitizer::length($s['border_radius']) ?: '0.75rem',
            '--card-radius' => Sanitizer::length($s['card_radius']) ?: '1rem',
            '--btn-radius' => Sanitizer::length($s['button_radius']) ?: '0.5rem',
        ];
        $css = ':root{';
        foreach ($vars as $k => $v) {
            $css .= $k . ':' . str_replace(['<', '>', '{', '}', ';'], '', $v) . ';';
        }
        return $css . '}';
    }

    /**
     * The admin's accent for this site (Website settings → Theme), so staff
     * can tell at a glance which website they are editing. Empty when unset.
     */
    public static function adminAccent(string $value): string
    {
        $hex = Sanitizer::color($value);
        if (!preg_match('/^#[0-9a-f]{6}$/i', $hex)) {
            return '';
        }
        $rgb = str_replace(' ', ', ', self::rgb($hex));
        $vars = '--brand:' . $hex . ';--brand-600:' . $hex . ';--brand-50:rgba(' . $rgb . ', .12);'
            . '--brand-grad:linear-gradient(135deg, ' . $hex . ' 0%, ' . $hex . ' 100%);';
        return ':root{' . $vars . '}:root[data-theme="dark"]{' . $vars . '--brand-50:rgba(' . $rgb . ', .2);}'
            . '.nav-link.active,.btn-primary,.brand-mark{box-shadow:0 6px 16px rgba(' . $rgb . ', .28);}';
    }

    private static function color(?string $value, string $fallback): string
    {
        $c = Sanitizer::color((string) $value);
        return $c !== '' ? $c : $fallback;
    }

    private static function number(?string $value, string $fallback): string
    {
        return preg_match('/^\d(\.\d{1,3})?$/', (string) $value) ? (string) $value : $fallback;
    }

    private static function rgb(string $hex): string
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if (!preg_match('/^[0-9a-f]{6}/i', $hex)) {
            return '0 97 255';
        }
        return hexdec(substr($hex, 0, 2)) . ' ' . hexdec(substr($hex, 2, 2)) . ' ' . hexdec(substr($hex, 4, 2));
    }
}
