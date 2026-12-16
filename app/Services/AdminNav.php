<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;

/** The admin sidebar: modules, their links and the permission each needs. */
final class AdminNav
{
    /** @return list<array{title:string, items:list<array{label:string,href:string,icon:string,perm:string|list<string>}>}> */
    public static function groups(): array
    {
        return [
            ['title' => 'Overview', 'items' => [
                ['label' => 'Dashboard', 'href' => '/admin', 'icon' => 'home', 'perm' => 'dashboard.view'],
            ]],
            ['title' => 'Website', 'items' => [
                ['label' => 'Pages', 'href' => '/admin/pages', 'icon' => 'file-text', 'perm' => 'pages.view'],
                ['label' => 'Builder templates', 'href' => '/admin/builder/templates', 'icon' => 'layout', 'perm' => 'pages.edit'],
                ['label' => 'Cities', 'href' => '/admin/cities', 'icon' => 'map-pin', 'perm' => 'pages.view'],
                ['label' => 'Navigation', 'href' => '/admin/navigation', 'icon' => 'navigation', 'perm' => 'navigation.manage'],
                ['label' => 'Media library', 'href' => '/admin/media', 'icon' => 'image', 'perm' => 'media.view'],
            ]],
            ['title' => 'Catalogue', 'items' => [
                ['label' => 'Products', 'href' => '/admin/products', 'icon' => 'package', 'perm' => 'products.view'],
                ['label' => 'Categories & brands', 'href' => '/admin/products/categories', 'icon' => 'tag', 'perm' => 'products.edit'],
            ]],
            ['title' => 'Manufacturing', 'items' => [
                ['label' => 'Overview', 'href' => '/admin/manufacturing', 'icon' => 'grid', 'perm' => 'manufacturing.view'],
                ['label' => 'Facilities', 'href' => '/admin/manufacturing/facilities', 'icon' => 'building', 'perm' => 'manufacturing.view'],
                ['label' => 'Capabilities', 'href' => '/admin/manufacturing/capabilities', 'icon' => 'settings', 'perm' => 'manufacturing.view'],
                ['label' => 'Technology partners', 'href' => '/admin/manufacturing/partners', 'icon' => 'link', 'perm' => 'manufacturing.view'],
                ['label' => 'Certifications', 'href' => '/admin/manufacturing/certifications', 'icon' => 'award', 'perm' => 'manufacturing.view'],
                ['label' => 'Milestones', 'href' => '/admin/manufacturing/milestones', 'icon' => 'calendar', 'perm' => 'manufacturing.view'],
            ]],
            ['title' => 'Blog', 'items' => [
                ['label' => 'Articles', 'href' => '/admin/blog', 'icon' => 'pen', 'perm' => 'blog.view'],
                ['label' => 'Categories & tags', 'href' => '/admin/blog/categories', 'icon' => 'folder', 'perm' => ['blog.categories', 'blog.tags']],
            ]],
            ['title' => 'Sales', 'items' => [
                ['label' => 'Leads', 'href' => '/admin/leads', 'icon' => 'inbox', 'perm' => 'leads.view'],
                ['label' => 'Pipeline', 'href' => '/admin/pipeline', 'icon' => 'kanban', 'perm' => 'leads.view'],
                ['label' => 'Customers', 'href' => '/admin/customers', 'icon' => 'briefcase', 'perm' => 'customers.view'],
                ['label' => 'Reports', 'href' => '/admin/reports', 'icon' => 'chart', 'perm' => 'leads.view'],
            ]],
            ['title' => 'Marketing', 'items' => [
                ['label' => 'Forms', 'href' => '/admin/forms', 'icon' => 'list', 'perm' => 'forms.view'],
                ['label' => 'Popups', 'href' => '/admin/popups', 'icon' => 'layers', 'perm' => 'marketing.manage'],
                ['label' => 'Lead magnets', 'href' => '/admin/lead-magnets', 'icon' => 'gift', 'perm' => 'marketing.manage'],
                ['label' => 'Tracking & tags', 'href' => '/admin/marketing', 'icon' => 'activity', 'perm' => 'marketing.manage'],
            ]],
            ['title' => 'SEO', 'items' => [
                ['label' => 'SEO settings', 'href' => '/admin/seo', 'icon' => 'search', 'perm' => 'seo.manage'],
                ['label' => 'Redirects', 'href' => '/admin/redirects', 'icon' => 'arrow-up-right', 'perm' => 'seo.manage'],
            ]],
            ['title' => 'Settings', 'items' => [
                ['label' => 'Website settings', 'href' => '/admin/settings', 'icon' => 'settings', 'perm' => 'settings.manage'],
                ['label' => 'Deskzo CRM', 'href' => '/admin/settings/deskzo', 'icon' => 'link', 'perm' => 'settings.manage', 'description' => 'Send website leads to Deskzo'],
                ['label' => 'Countries', 'href' => '/admin/countries', 'icon' => 'globe', 'perm' => 'countries.manage'],
                ['label' => 'Email templates', 'href' => '/admin/email-templates', 'icon' => 'mail', 'perm' => 'settings.manage'],
            ]],
            ['title' => 'Team', 'items' => [
                ['label' => 'Staff', 'href' => '/admin/staff', 'icon' => 'users', 'perm' => 'staff.manage'],
                ['label' => 'Roles & permissions', 'href' => '/admin/staff/roles', 'icon' => 'shield', 'perm' => 'staff.manage'],
                ['label' => 'Sites', 'href' => '/admin/sites', 'icon' => 'globe', 'perm' => 'sites.manage', 'description' => 'Websites served by this admin'],
                ['label' => 'Audit log', 'href' => '/admin/audit', 'icon' => 'history', 'perm' => 'audit.view'],
            ]],
            ['title' => 'System', 'items' => [
                ['label' => 'Backup & restore', 'href' => '/admin/backups', 'icon' => 'database', 'perm' => 'backup.view'],
                ['label' => 'Recycle bin', 'href' => '/admin/trash', 'icon' => 'trash-restore', 'perm' => ['pages.delete', 'products.delete', 'blog.delete', 'forms.delete', 'leads.delete', 'manufacturing.delete']],
            ]],
        ];
    }

    /** Groups filtered to what the signed-in user may open and the modules that are switched on. */
    public static function visible(): array
    {
        $crm = Modules::enabled('crm');
        $out = [];
        foreach (self::groups() as $group) {
            $items = array_values(array_filter($group['items'], static function (array $item): bool {
                if (Modules::blocks($item['href'])) {
                    return false;
                }
                return is_array($item['perm']) ? Auth::canAny($item['perm']) : Auth::can($item['perm']);
            }));
            if ($items === []) {
                continue;
            }
            // Without the sales CRM, form submissions are simply enquiries.
            if (!$crm && $group['title'] === 'Sales') {
                $group['title'] = 'Enquiries';
                foreach ($items as &$item) {
                    if ($item['href'] === '/admin/leads') {
                        $item['label'] = 'Contact enquiries';
                    }
                }
                unset($item);
            }
            $out[] = ['title' => $group['title'], 'items' => $items];
        }
        return $out;
    }

    /**
     * The one menu address to highlight for $path: the longest that matches, so
     * /admin/products/categories lights up "Categories & brands" and not "Products" too.
     */
    public static function activeHref(string $path): ?string
    {
        $best = null;
        foreach (self::visible() as $group) {
            foreach ($group['items'] as $item) {
                if (self::isActive($item['href'], $path) && strlen($item['href']) > strlen((string) $best)) {
                    $best = $item['href'];
                }
            }
        }
        return $best;
    }

    public static function isActive(string $href, string $path): bool
    {
        if ($href === '/admin') {
            return $path === '/admin';
        }
        return $path === $href || str_starts_with($path, $href . '/');
    }
}
