<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Site themes: a visual identity chosen per site in Website settings → Theme.
 *
 * A theme is two things:
 *  - a CSS layer (public/assets/css/themes/<key>.css) loaded after site.css.
 *    It shapes components — type treatment, buttons, cards, sections, header,
 *    footer — and reads every colour, font and size from the brand variables,
 *    so the Brand & design settings still win;
 *  - an optional starting point for those brand settings (colours, fonts,
 *    radii). Applying it overwrites the Brand & design values once; after that
 *    they can be adjusted freely;
 *  - optionally, extra stylesheets and scripts (the Showcase theme's motion).
 *
 * "default" is the original look: no extra stylesheet.
 */
final class Themes
{
    /** @var array<string, array{label:string, description:string, preset:array<string, string>, styles?:list<string>, scripts?:list<string>}> */
    public const ALL = [
        'default' => [
            'label' => 'Original',
            'description' => 'The platform\'s own look. No theme layer.',
            'preset' => [],
        ],
        'corporate-group' => [
            'label' => 'Corporate group — editorial',
            'description' => 'Navy, white and metallic grey. Serif display headlines, generous whitespace, hairline rules and square-edged components. Made for Styleiin Group.',
            'preset' => [
                'color_primary' => '#12284C', 'color_secondary' => '#0A1A33', 'color_accent1' => '#8A94A6', 'color_accent2' => '#C5CBD3',
                'color_background' => '#FFFFFF', 'color_text' => '#0A1A33', 'color_muted' => '#5A6478', 'color_border' => '#DDE1E7',
                'heading_font' => 'Playfair Display', 'heading_weight' => '500', 'body_font' => 'Manrope', 'body_weight' => '400',
                'base_font_size' => '17px', 'body_line_height' => '1.7', 'heading_line_height' => '1.1',
                'container_width' => '76rem', 'section_spacing' => '7rem', 'section_spacing_mobile' => '4rem',
                'border_radius' => '0px', 'card_radius' => '0px', 'button_radius' => '0px',
            ],
        ],
        'industrial-india' => [
            'label' => 'Industrial — precision manufacturing',
            'description' => 'White, navy and metallic grey. Tight grotesk headlines, engineering-grid details, strong data emphasis and compact corners. Made for Styleiin India.',
            'preset' => [
                'color_primary' => '#1B3A6B', 'color_secondary' => '#0D1F3C', 'color_accent1' => '#6E7681', 'color_accent2' => '#A9B0BA',
                'color_background' => '#FFFFFF', 'color_text' => '#0D1F3C', 'color_muted' => '#555F6D', 'color_border' => '#D9DEE5',
                'heading_font' => 'Inter Tight', 'heading_weight' => '700', 'body_font' => 'Inter', 'body_weight' => '400',
                'base_font_size' => '16px', 'body_line_height' => '1.6', 'heading_line_height' => '1.05',
                'container_width' => '78rem', 'section_spacing' => '6rem', 'section_spacing_mobile' => '3.5rem',
                'border_radius' => '2px', 'card_radius' => '2px', 'button_radius' => '2px',
            ],
        ],
        'tech-shypl' => [
            'label' => 'Technology — engineering innovation',
            'description' => 'Charcoal, silver and white with a controlled teal accent. Geometric headlines, dark technical sections and crisp outlines. Made for SHYPL.',
            'preset' => [
                'color_primary' => '#0F7C7A', 'color_secondary' => '#1E2226', 'color_accent1' => '#B8BEC6', 'color_accent2' => '#3A4148',
                'color_background' => '#FFFFFF', 'color_text' => '#1E2226', 'color_muted' => '#5C636B', 'color_border' => '#DCE0E4',
                'heading_font' => 'Sora', 'heading_weight' => '600', 'body_font' => 'Inter', 'body_weight' => '400',
                'base_font_size' => '16px', 'body_line_height' => '1.65', 'heading_line_height' => '1.1',
                'container_width' => '76rem', 'section_spacing' => '6rem', 'section_spacing_mobile' => '3.5rem',
                'border_radius' => '6px', 'card_radius' => '8px', 'button_radius' => '4px',
            ],
        ],
        'showcase' => [
            'label' => 'Showcase — photo panels and motion',
            'description' => 'Full-photo heroes, rounded panels, soft grey cards and pill buttons, with scroll-driven motion. Keeps this site\'s own colours and fonts. Works on every site.',
            // Corners and spacing only: each site keeps its own colours and fonts.
            'preset' => [
                'container_width' => '80rem', 'section_spacing' => '6.5rem', 'section_spacing_mobile' => '4rem',
                'border_radius' => '14px', 'card_radius' => '22px', 'button_radius' => '999px',
            ],
            // Loaded (deferred, in this order) on public pages only, never in the builder.
            // GSAP and ScrollTrigger 3.15.1, Lenis 1.3.30: see public/assets/vendor/README.md.
            'styles' => ['vendor/lenis.css'],
            'scripts' => ['vendor/gsap.min.js', 'vendor/ScrollTrigger.min.js', 'vendor/lenis.min.js', 'js/showcase.js'],
        ],
    ];

    public static function valid(string $key): bool
    {
        return isset(self::ALL[$key]);
    }

    /** The active site's theme key. */
    public static function current(): string
    {
        $key = (string) Settings::get('website', 'site_theme', 'default');
        return self::valid($key) ? $key : 'default';
    }

    /** Asset path of the theme layer, or null for the original look. */
    public static function stylesheet(?string $key = null): ?string
    {
        $key ??= self::current();
        return $key === 'default' ? null : 'css/themes/' . $key . '.css';
    }

    /** Extra stylesheets the theme needs (asset paths). @return list<string> */
    public static function styles(?string $key = null): array
    {
        return self::ALL[$key ?? self::current()]['styles'] ?? [];
    }

    /** Scripts the theme adds to public pages (asset paths, in load order). @return list<string> */
    public static function scripts(?string $key = null): array
    {
        return self::ALL[$key ?? self::current()]['scripts'] ?? [];
    }

    /** @return array<string, string> key => label */
    public static function options(): array
    {
        return array_map(static fn (array $t) => $t['label'], self::ALL);
    }

    /** Write a theme's brand starting point into the active site's settings. @return list<string> keys changed */
    public static function applyPreset(string $key): array
    {
        $preset = self::ALL[$key]['preset'] ?? [];
        if ($preset === []) {
            return [];
        }
        Settings::save('website', $preset, true);
        // The footer follows the theme's secondary colour unless someone picks one later.
        Settings::save('footer', ['background' => ''], true);
        return array_keys($preset);
    }
}
