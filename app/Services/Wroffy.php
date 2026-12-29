<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\ErrorHandler;
use App\Core\Installation;
use App\Core\Response;
use App\Core\Sites;
use Throwable;
use Wroffy\Connector\Connector;
use Wroffy\Connector\Usage\UsageMeter;

/**
 * Link to the Wroffy portal (sites.wroffy.online).
 *
 * Every site of this installation (the primary one and each added site)
 * registers its own domain on its own, with no key needed, and then sends a
 * heartbeat every few hours after the visitor already has their page. The
 * portal lists each one under Sites with its PHP / server details, storage
 * (files, uploads, database) and traffic (page views, bandwidth).
 *
 * Only reporting: this does not install updates or plugins. The code is
 * deployed from Git, and nothing here can change a file of the site.
 * Nothing here ever throws into a request: a portal outage is invisible
 * to visitors.
 */
final class Wroffy
{
    public const PORTAL_URL = 'https://sites.wroffy.online';

    /** Product slug in the portal: keyless installs go under its "Unassigned installs" license (OPEN-STYLEIIN). */
    public const PRODUCT = 'styleiin';

    /** @var array<string, Connector> one connector per site key */
    private static array $connectors = [];

    /**
     * Host names that are never reported: local development, test fixtures
     * and CI. Matched against the site's own address.
     */
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]', '*.localhost', '*.test', '*.local', '*.example', '*.invalid', 'example.com', 'example.org', 'example.net', '*.example.com', '*.example.org', '*.example.net'];

    /** Tests switch this off so a test run never contacts the real portal. */
    public static bool $enabled = true;

    /** For tests: another portal address and work folder (null = the real ones). */
    public static ?string $portalOverride = null;
    public static ?string $workDirOverride = null;

    /** For tests: forget the connectors so the next call builds fresh ones. */
    public static function reset(): void
    {
        self::$connectors = [];
    }

    public static function boot(): void
    {
        static $loaded = false;
        if (!$loaded) {
            require_once BASE_PATH . '/app/Vendor/wroffy-connector/autoload.php';
            $loaded = true;
        }
    }

    /** Private folder of the active site: its own install id, token and traffic counters. */
    public static function workDir(): string
    {
        $root = self::$workDirOverride ?? BASE_PATH . '/storage/wroffy';
        return $root . '/' . Sites::current();
    }

    /** The portal address (an installation can point at a staging portal: 'wroffy_portal_url'). */
    public static function portalUrl(): string
    {
        return rtrim(self::$portalOverride ?? ((string) (Installation::read()['wroffy_portal_url'] ?? '') ?: self::PORTAL_URL), '/');
    }

    public static function licenseKey(): string
    {
        return (string) (Installation::read()['wroffy_license_key'] ?? '');
    }

    /** The connector of the active site. */
    public static function connector(): Connector
    {
        self::boot();
        $key = Sites::current();
        if (!isset(self::$connectors[$key])) {
            $dir = self::workDir();
            if (!is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            $url = rtrim((string) config('app.url'), '/');
            self::$connectors[$key] = new Connector([
                'portal_url' => self::portalUrl(),
                'license_key' => self::licenseKey(),
                'product' => self::PRODUCT,
                'app_version' => (string) config('app.version'),
                'framework' => 'styleiin',
                'storage' => $dir . '/connector.json',
                // Always the site's own address: every site shares one document
                // root, and a cron run has no HTTP host at all.
                'domain' => $url !== '' ? (string) parse_url($url, PHP_URL_HOST) : null,
                'url' => $url !== '' ? $url : null,
                'usage' => self::meter(),
                'meta' => static fn () => [
                    'site_name' => (string) Settings::get('website', 'site_name', ''),
                    'site_key' => Sites::current(),
                    'primary' => Sites::isPrimary(),
                    'admin_email' => (string) (DB::value('SELECT email FROM users ORDER BY id LIMIT 1') ?? ''),
                ],
            ]);
        }
        return self::$connectors[$key];
    }

    public static function meter(): UsageMeter
    {
        self::boot();
        return new UsageMeter([
            'work_dir' => self::workDir(),
            'root' => BASE_PATH,
            'uploads' => (string) config('app.upload_dir'),
            'pdo' => static fn () => DB::pdo(),
        ]);
    }

    /**
     * Count one visitor page view for the portal's traffic numbers. Admin
     * pages, sign-in, the cron address, errors, bots and non-GET requests are
     * not counted.
     */
    public static function countVisit(Response $response): void
    {
        try {
            if (!self::shouldReport() || $response->status >= 300) {
                return;
            }
            $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
            $login = (string) config('app.login_path');
            foreach (['/admin', '/auth', '/cron', '/install', $login] as $private) {
                if ($private !== '' && $private !== '/' && str_starts_with($path, $private)) {
                    return;
                }
            }
            if ($path === '/health') {
                return;
            }
            $bytes = $response->file !== null ? (int) @filesize($response->file) : strlen($response->body);
            self::meter()->hit($bytes);
        } catch (Throwable $e) {
            ErrorHandler::report($e);
        }
    }

    /**
     * Register / heartbeat the active site when due. Cheap (a file read) when
     * nothing is due, never throws, and runs after the response has been sent.
     */
    public static function maybeHeartbeat(): void
    {
        try {
            if (!self::shouldReport()) {
                return;
            }
            self::connector()->maybeHeartbeat();
        } catch (Throwable $e) {
            ErrorHandler::report($e);
        }
    }

    /** True when this site should talk to the portal: installed, with a real public address. */
    public static function shouldReport(): bool
    {
        if (!self::$enabled || !Installation::installed()) {
            return false;
        }
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        return $host !== '' && !self::isLocalHost($host);
    }

    public static function isLocalHost(string $host): bool
    {
        $host = strtolower(trim($host));
        foreach (self::LOCAL_HOSTS as $pattern) {
            if (fnmatch($pattern, $host)) {
                return true;
            }
        }
        return false;
    }
}
