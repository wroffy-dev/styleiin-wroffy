<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Starting configurations for a fresh site database.
 *
 * "corporate" is for company websites (manufacturing groups, subsidiaries):
 *  - one market, India, with no phone number, email or address — verified
 *    contact details are entered by a person, never invented;
 *  - no demo pages, products, posts or enquiries;
 *  - the sales-team modules (pipeline CRM, city pages, extra markets, Deskzo)
 *    switched off; enquiries, products, forms, media, blog and SEO stay on.
 *    Any of them can be switched back on in Website settings → Modules;
 *  - the chosen site theme, with its colours and fonts as the starting brand.
 */
final class SiteProfile
{
    public const PROFILES = [
        'corporate' => 'Corporate website — no demo content',
        'demo' => 'Sample website with demo content',
    ];

    /** Modules a corporate website starts without. */
    public const CORPORATE_MODULES_OFF = ['crm', 'cities', 'markets', 'deskzo'];

    /** Apply the corporate profile to the active site's (fresh) database. Idempotent. */
    public static function corporate(string $name = '', string $theme = 'default'): void
    {
        DB::query(
            "INSERT IGNORE INTO countries (name, code, slug, locale, currency, currency_symbol, phone_code, timezone, is_default, is_active, is_published, sort_order, settings)
             VALUES ('India', 'IN', '', 'en-IN', 'INR', '₹', '+91', 'Asia/Kolkata', 1, 1, 1, 0, ?)",
            [json_encode($name !== '' ? ['company_name' => $name] : new \stdClass())]
        );
        Settings::save('modules', array_fill_keys(self::CORPORATE_MODULES_OFF, false), true);
        Settings::save('product', ['showcase_mode' => true], true);
        // No borrowed marketing line in the footer: the company writes its own.
        Settings::save('footer', ['about' => ''], true);
        $theme = Themes::valid($theme) ? $theme : 'default';
        // A company site's header asks for contact, not a sale; no placeholder tagline.
        $website = ['site_theme' => $theme, 'header_cta_label' => 'Contact us', 'tagline' => ''];
        if ($name !== '') {
            $website['site_name'] = $name;
        }
        Settings::save('website', $website, true);
        Themes::applyPreset($theme);
    }
}
