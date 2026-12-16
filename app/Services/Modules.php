<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Optional modules, switched on or off per installation in
 * Admin → Website settings → Modules.
 *
 * A switched-off module disappears from the admin menu and its admin
 * addresses answer 404, exactly like an address that does not exist. Its
 * tables and data stay as they are, so switching it back on loses nothing.
 * Every module is on by default, so an existing installation behaves exactly
 * as before until someone turns one off.
 */
final class Modules
{
    /**
     * module => [label, description, admin path prefixes, admin path patterns]
     *
     * @var array<string, array{0:string, 1:string, 2:list<string>, 3?:list<string>}>
     */
    public const ALL = [
        'crm' => [
            'Sales CRM',
            'Pipeline board, customers, sales reports and converting an enquiry into a customer. When off, form submissions are kept as "Enquiries".',
            ['/admin/pipeline', '/admin/customers', '/admin/reports'],
            ['#^/admin/leads/\d+/convert$#'],
        ],
        'catalogue' => [
            'Products',
            'Products, their categories and brands, and product page templates.',
            ['/admin/products'],
            ['#^/admin/products/\d+/design$#'],
        ],
        'cities' => [
            'City pages',
            'The city list and the city page generator. Only use it with genuinely local content for each city.',
            ['/admin/cities'],
        ],
        'popups' => [
            'Popups & lead magnets',
            'Popups on the public site and gated downloads.',
            ['/admin/popups', '/admin/lead-magnets'],
        ],
        'markets' => [
            'Countries & markets',
            'More than one country site (e.g. /ae) with its own pages, menus and prices, and the country switcher.',
            ['/admin/countries', '/admin/country'],
        ],
        'manufacturing' => [
            'Manufacturing',
            'Facilities, capabilities, technology partners, certifications and milestones, and the Manufacturing widgets in the builder.',
            ['/admin/manufacturing'],
        ],
        'deskzo' => [
            'Deskzo CRM',
            'Sends website enquiries to Deskzo\'s Lead Capture API.',
            ['/admin/settings/deskzo'],
            ['#^/admin/leads/\d+/deskzo$#'],
        ],
    ];

    public static function enabled(string $module): bool
    {
        if (!isset(self::ALL[$module])) {
            return true;
        }
        return (bool) Settings::get('modules', $module, true);
    }

    /** The module that owns an admin address, or null when no optional module does. */
    public static function forPath(string $path): ?string
    {
        foreach (self::ALL as $module => $def) {
            foreach ($def[2] as $prefix) {
                if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                    return $module;
                }
            }
            foreach ($def[3] ?? [] as $pattern) {
                if (preg_match($pattern, $path)) {
                    return $module;
                }
            }
        }
        return null;
    }

    /** True when $path belongs to a module that is switched off. */
    public static function blocks(string $path): bool
    {
        $module = self::forPath($path);
        return $module !== null && !self::enabled($module);
    }
}
