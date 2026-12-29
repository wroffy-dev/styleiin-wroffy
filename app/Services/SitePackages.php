<?php

declare(strict_types=1);

namespace App\Services;

use App\Builder\Controls;
use App\Builder\Elements;
use App\Cms\Blocks;
use App\Cms\Icons;
use App\Core\DB;
use App\Core\Sites;
use App\Core\ValidationException;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

/**
 * The websites that ship with the code: deploy/site-packages/<domain>/ holds a
 * site's pages, photos, forms and menus as source files. load() turns a folder
 * into a package and puts it live on the active site through SiteImport, so no
 * file has to be built, downloaded or uploaded by hand.
 *
 * A package folder holds:
 *   package.php   returns the manifest as a PHP array; each page carries its layout
 *                 under "elements" (built with the pk_* helpers in helpers.php)
 *   media/        images, referenced from the package as "pkg:media/<path>"
 *
 * Loading replaces the pages, forms, menus and brand settings the package holds. It
 * never runs by itself on a site that is in use: only while a new site is set up, or
 * when an administrator asks for it. Manufacturing facts still arrive as unverified
 * drafts (see SiteImport).
 */
final class SitePackages
{
    /** The settings row that remembers what was loaded. */
    private const STATE = '_content';

    public static function dir(): string
    {
        return BASE_PATH . '/deploy/site-packages';
    }

    /** Package names (the folder names, which are the sites' domains). @return list<string> */
    public static function names(): array
    {
        $names = [];
        foreach (glob(self::dir() . '/*/package.php') ?: [] as $file) {
            $name = basename(dirname($file));
            if (preg_match('/^[a-z0-9][a-z0-9.-]*$/', $name)) {
                $names[] = $name;
            }
        }
        sort($names);
        return $names;
    }

    /** Choices for a form. @return array<string, string> */
    public static function options(string $none): array
    {
        $names = self::names();
        return ['' => $none] + array_combine($names, $names);
    }

    /** The package made for one of these host names, or ''. @param list<string> $hosts */
    public static function forHosts(array $hosts): string
    {
        foreach ($hosts as $host) {
            $host = (string) preg_replace('/^www\./', '', strtolower($host));
            if (in_array($host, self::names(), true)) {
                return $host;
            }
        }
        return '';
    }

    /**
     * What a site has loaded and what suits it.
     *
     * @return array{package:string, loaded_at:string, status:'none'|'current'|'update'}
     */
    public static function state(array $site): array
    {
        $row = Sites::connection($site['key'])->query("SELECT data FROM settings WHERE `group` = '" . self::STATE . "'")->fetchColumn();
        $saved = is_string($row) ? (array) json_decode($row, true) : [];
        $package = (string) ($saved['package'] ?? '');
        if (!in_array($package, self::names(), true)) {
            return ['package' => self::forHosts(Sites::hostsOf($site)), 'loaded_at' => '', 'status' => 'none'];
        }
        return [
            'package' => $package,
            'loaded_at' => (string) ($saved['loaded_at'] ?? ''),
            'status' => ($saved['stamp'] ?? '') === self::stamp($package) ? 'current' : 'update',
        ];
    }

    /**
     * Put a package live on the active site, replacing the pages, forms and menus it holds.
     * Needs a signed-in administrator (or Auth::actAs): SiteImport checks each permission.
     * A site that already has pages gets a database backup first.
     *
     * @return array SiteImport's report
     */
    public static function load(string $name, int $userId): array
    {
        if (!in_array($name, self::names(), true)) {
            throw ValidationException::with('package', 'That website content is not part of this version of the code.');
        }
        $lock = fopen(BASE_PATH . '/storage/cache/content-load.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw ValidationException::with('package', 'Website content is being loaded already. Wait a moment, then reload the page.');
        }
        $zip = (string) tempnam(sys_get_temp_dir(), 'pkg');
        try {
            @set_time_limit(600);
            ignore_user_abort(true);
            if ((int) DB::value('SELECT COUNT(*) FROM pages') > 0) {
                Backups::create('DATABASE', 'MANUAL', $userId, 'Before loading website content: ' . $name);
            }
            self::build($name, $zip);
            $images = json_decode((string) DB::value("SELECT data FROM settings WHERE `group` = '" . self::STATE . "'"), true)['images'] ?? [];
            $report = SiteImport::run($zip, [
                'reuse' => is_array($images) ? array_filter($images, 'is_string') : [],
                'country_id' => (int) DB::value('SELECT id FROM countries ORDER BY is_default DESC, id LIMIT 1'),
                'existing' => 'draft', 'templates' => true, 'menus' => true, 'redirects' => true, 'replace' => true,
            ], $userId);
            DB::upsert('settings', ['group' => self::STATE, 'data' => [
                'package' => $name, 'stamp' => self::stamp($name), 'loaded_at' => now(),
                // Where each photo went, so loading again uses it instead of storing a copy.
                'images' => array_column($report['images'], 'url', 'path'),
            ]], ['data']);
            return $report;
        } finally {
            @unlink($zip);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** One line about a finished load. */
    public static function summary(array $report): string
    {
        $facts = count($report['manufacturing']);
        return count($report['pages']) . ' pages are live, with their photos, forms and menus.'
            . ($facts ? " $facts manufacturing records arrived as drafts: check and publish them in Manufacturing." : '')
            . ($report['warnings'] ? ' Notes: ' . implode(' ', array_slice($report['warnings'], 0, 3)) : '');
    }

    /** Changes when any file of the package does. Line endings do not count, as git and ZIP uploads change them. */
    public static function stamp(string $name): string
    {
        $dir = self::dir() . '/' . $name;
        $text = static fn (string $file) => md5(str_replace("\r\n", "\n", (string) file_get_contents($file)));
        $parts = ['helpers' => $text(self::dir() . '/helpers.php'), 'package' => $text($dir . '/package.php')];
        foreach (self::media($name) as $rel => $path) {
            $parts[$rel] = (string) md5_file($path);
        }
        ksort($parts);
        return md5((string) json_encode($parts));
    }

    /**
     * Writes the package ZIP. Checks every element type and setting key against the
     * builder's own definitions, every icon name and every pkg:media reference, and stops
     * on the first problem, so a typo cannot silently drop a section.
     *
     * @return array{pages:int, images:int, records:int, warnings:list<string>}
     */
    public static function build(string $name, string $out): array
    {
        if (!in_array($name, self::names(), true)) {
            throw new RuntimeException("there is no package \"$name\"");
        }
        require_once self::dir() . '/helpers.php';
        $package = (static fn (string $__file) => require $__file)(self::dir() . '/' . $name . '/package.php');
        if (!is_array($package) || empty($package['pages'])) {
            throw new RuntimeException('package.php must return the manifest with at least one page');
        }

        $warnings = [];
        $media = self::media($name);
        foreach ($media as $rel => $path) {
            if (!preg_match('#^media/[A-Za-z0-9_\-./]+\.(jpe?g|png|webp|gif|svg)$#', $rel)) {
                throw new RuntimeException("$rel: media names may use letters, digits, - _ . / and an image extension only");
            }
            if (filesize($path) > 400 * 1024) {
                $warnings[] = "$rel is " . round(filesize($path) / 1024) . ' KB (aim for 400 KB or less)';
            }
        }

        $files = [];
        foreach ($package['pages'] as &$page) {
            $slug = (string) ($page['slug'] ?? '');
            $file = 'pages/' . ($slug === '' ? 'home' : str_replace('/', '--', $slug)) . '.json';
            $elements = $page['elements'] ?? null;
            if (!is_array($elements) || $elements === []) {
                throw new RuntimeException("page \"$slug\": no elements");
            }
            self::check($elements, "page \"$slug\"");
            if (isset($page['schema_type']) && !isset(Seo::PAGE_TYPES[$page['schema_type']])) {
                throw new RuntimeException("page \"$slug\": unknown schema_type \"{$page['schema_type']}\"");
            }
            $counter = 0;
            $files[$file] = (string) json_encode([
                'format' => 'builder-layout', 'version' => 1, 'kind' => 'page', 'name' => (string) $page['title'],
                'layout' => ['version' => 1, 'elements' => self::withIds($elements, $file, $counter)],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            unset($page['elements']);
            $page['file'] = $file;
        }
        unset($page);

        $manifest = ['format' => SiteImport::FORMAT, 'version' => SiteImport::VERSION] + $package;
        $files = ['manifest.json' => (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)] + $files;

        // Every pkg:media reference must point at a file in media/.
        $referenced = [];
        foreach ($files as $json) {
            preg_match_all('#pkg:(media/[A-Za-z0-9_\-./]+)#', $json, $m);
            foreach ($m[1] as $ref) {
                if (!isset($media[$ref])) {
                    throw new RuntimeException("pkg:$ref is referenced but not in the media folder");
                }
                $referenced[$ref] = true;
            }
        }
        foreach (array_diff_key($media, $referenced) as $rel => $_) {
            $warnings[] = "$rel is not used by the package";
        }

        $zip = new ZipArchive();
        if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("cannot write $out");
        }
        foreach ($files as $entry => $data) {
            $zip->addFromString($entry, $data);
        }
        foreach (array_intersect_key($media, $referenced) as $rel => $path) {
            $zip->addFile($path, $rel);
        }
        if (!$zip->close()) {
            throw new RuntimeException("cannot write $out");
        }
        return [
            'pages' => count($package['pages']), 'images' => count($referenced),
            'records' => array_sum(array_map('count', (array) ($package['manufacturing'] ?? []))), 'warnings' => $warnings,
        ];
    }

    /** The package's images. @return array<string, string> package path => file */
    private static function media(string $name): array
    {
        $root = self::dir() . '/' . $name . '/media';
        $media = [];
        foreach (is_dir($root) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) : [] as $file) {
            $media['media/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = $file->getPathname();
        }
        return $media;
    }

    /** @param list<array> $elements */
    private static function check(array $elements, string $where): void
    {
        $icons = array_flip(Icons::names());
        foreach ($elements as $i => $el) {
            $type = (string) ($el['type'] ?? '');
            $at = "$where > " . ($type ?: '?') . " #$i";
            if (!Elements::exists($type)) {
                throw new RuntimeException("$at: unknown element type");
            }
            $keys = self::allowed($type);
            foreach ($el['settings'] ?? [] as $key => $_) {
                if (!isset($keys[$key])) {
                    throw new RuntimeException("$at: unknown setting \"$key\"");
                }
            }
            array_walk_recursive($el['settings'], static function ($v, $k) use ($icons, $at): void {
                if (($k === 'icon' || $k === 'bullet_icon') && is_string($v) && $v !== '' && !isset($icons[$v])) {
                    throw new RuntimeException("$at: unknown icon \"$v\"");
                }
            });
            self::check($el['children'] ?? [], $at);
        }
    }

    /** Settings an element may carry: its controls (with tablet/mobile variants) and, for blocks, the block's fields. @return array<string, true> */
    private static function allowed(string $type): array
    {
        $keys = [];
        foreach (Elements::controls($type) as $c) {
            foreach (Controls::DEVICES as $suffix) {
                $keys[$c['key'] . $suffix] = true;
            }
        }
        $def = Elements::get($type);
        if (isset($def['block'])) {
            foreach (Blocks::all()[$def['block']]['fields'] as $f) {
                $keys[$f[0]] = true;
            }
            $keys['_design'] = true;
        }
        return $keys;
    }

    /** Stable ids, so rebuilding an unchanged package gives the same files. @param list<array> $elements @return list<array> */
    private static function withIds(array $elements, string $file, int &$counter): array
    {
        foreach ($elements as &$el) {
            $el['id'] = substr(md5($file . '#' . $counter++), 0, 8);
            if (isset($el['children'])) {
                $el['children'] = self::withIds($el['children'], $file, $counter);
            }
        }
        return $elements;
    }
}
