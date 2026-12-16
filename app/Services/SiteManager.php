<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Installation;
use App\Core\Migrator;
use App\Core\Permissions;
use App\Core\Sites;
use App\Core\ValidationException;
use PDO;
use PDOException;
use Throwable;

/**
 * Adds, edits and removes the websites served by this installation
 * (Admin → Sites). The registry itself is read by App\Core\Sites.
 *
 * Rules that keep the sites apart:
 *  - every site has its own database; two sites never share one;
 *  - a database is accepted for a new site only when it is empty, or when it
 *    already belongs to this installation (same encryption key);
 *  - a domain answers for one site only;
 *  - removing a site only takes it out of the registry. Its database and
 *    files stay where they are, so nothing is lost by a wrong click.
 *  - the primary site (the one the admin runs on) cannot be removed, and
 *    its address and database are changed in Website settings → System.
 */
final class SiteManager
{
    /** Keys that would clash with the admin's own addresses under /admin/sites/. */
    private const RESERVED_KEYS = ['new', 'switch', 'sync'];

    /**
     * @param array<string, mixed> $in
     * @return string the new site's key
     */
    public static function add(array $in, array $actor): string
    {
        $v = self::validate($in, null);
        $pdo = self::open($v['database']);
        $fresh = self::assertUsable($pdo);
        $theme = Themes::valid((string) ($in['theme'] ?? '')) ? (string) $in['theme'] : 'default';

        $data = Installation::read();
        $sites = self::registry();
        $sites[$v['key']] = [
            'name' => $v['name'],
            'url' => $v['url'],
            'hosts' => $v['hosts'],
            'database' => $v['database'],
            'storage_dir' => 'sites/' . $v['key'],
        ];
        $wasMulti = Sites::multi();
        if (!$wasMulti) {
            // Becoming a multi-site installation: everyone who works on the
            // site today keeps working on it.
            DB::query(
                'INSERT IGNORE INTO user_sites (user_id, site_key) SELECT id, ? FROM users WHERE deleted_at IS NULL',
                [Sites::primary()]
            );
        }
        if (($actor['role_slug'] ?? '') !== 'super-admin') {
            DB::query('INSERT IGNORE INTO user_sites (user_id, site_key) VALUES (?, ?)', [(int) $actor['id'], $v['key']]);
        }
        Installation::write(['primary' => Sites::primary(), 'sites' => $sites]);

        $back = Sites::current();
        try {
            Sites::activate($v['key']);
            self::prepare($v['name'], $theme, $fresh);
        } catch (Throwable $e) {
            Sites::activate($back);
            // Leave the registry as it was; the database keeps whatever was created.
            Installation::write(['primary' => $data['primary'] ?? null, 'sites' => $data['sites'] ?? null]);
            DB::delete('user_sites', ['site_key' => $v['key']]);
            throw new ValidationException([], 'The new site could not be set up: ' . $e->getMessage());
        }
        Sites::activate($back);
        Sites::replicateIdentity($v['key']);
        return $v['key'];
    }

    /** @param array<string, mixed> $in */
    public static function update(string $key, array $in): void
    {
        $site = Sites::get($key) ?? throw ValidationException::with('key', 'That site does not exist.');
        $v = self::validate($in + ['key' => $key], $site);
        $sites = self::registry();
        $entry = $sites[$key] ?? [];
        $entry['name'] = $v['name'];
        $entry['hosts'] = $v['hosts'];
        if (!$site['primary']) {
            $entry['url'] = $v['url'];
            if ($v['database'] !== $site['database']) {
                $pdo = self::open($v['database']);
                if (!self::belongsHere($pdo)) {
                    throw ValidationException::with('db_name', 'That database does not hold this site. Point it at the database this site was created in.');
                }
                $entry['database'] = $v['database'];
            }
        }
        $sites[$key] = $entry;
        Installation::write(['sites' => $sites]);
    }

    /** Take a site out of the registry. Its database and files are left untouched. */
    public static function remove(string $key): void
    {
        $site = Sites::get($key) ?? throw ValidationException::with('key', 'That site does not exist.');
        if ($site['primary']) {
            throw new ValidationException([], 'The primary site runs the admin and cannot be removed.');
        }
        DB::delete('user_sites', ['site_key' => $key]);
        Installation::write(['sites' => self::registry(without: $key)]);
    }

    /** Who may work on which site: the editor can grant or take away only the sites they can open themselves. @param list<string> $keys */
    public static function saveAccess(int $userId, array $keys, array $editor): void
    {
        if (!Sites::multi()) {
            return;
        }
        $mine = Sites::accessFor($editor);
        $keys = array_values(array_intersect($mine, array_map('strval', $keys)));
        foreach ($mine as $k) {
            if (in_array($k, $keys, true)) {
                DB::query('INSERT IGNORE INTO user_sites (user_id, site_key) VALUES (?, ?)', [$userId, $k]);
            } else {
                DB::query('DELETE FROM user_sites WHERE user_id = ? AND site_key = ?', [$userId, $k]);
            }
        }
    }

    /** @return list<string> */
    public static function accessOf(int $userId): array
    {
        return array_map('strval', DB::column('SELECT site_key FROM user_sites WHERE user_id = ?', [$userId]));
    }

    // ---------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $in
     * @param array<string, mixed>|null $current the site being edited
     * @return array{key:string, name:string, url:string, hosts:list<string>, database:array<string, mixed>}
     */
    private static function validate(array $in, ?array $current): array
    {
        $errors = [];
        $str = static fn (string $k, int $max = 200) => mb_substr(trim((string) ($in[$k] ?? '')), 0, $max);
        $isPrimary = $current['primary'] ?? false;

        $key = $current['key'] ?? strtolower($str('key', 31));
        if ($current === null) {
            if (!preg_match(Sites::KEY_PATTERN, $key) || in_array($key, self::RESERVED_KEYS, true)) {
                $errors['key'] = 'Use 2–31 lower-case letters, numbers and hyphens, starting with a letter.';
            } elseif (Sites::get($key) !== null) {
                $errors['key'] = 'Another site already uses this key.';
            }
        }

        $name = $str('name', 120);
        if ($name === '') {
            $errors['name'] = 'Enter the site name.';
        }

        $url = $isPrimary ? (string) $current['url'] : rtrim($str('url', 255), '/');
        if (!$isPrimary && ($error = Installer::urlError($url))) {
            $errors['url'] = $error;
        }

        $rawHosts = preg_split('/[\s,]+/', strtolower($str('hosts', 2000))) ?: [];
        $hosts = Sites::cleanHosts(array_filter($rawHosts));
        if (count($hosts) !== count(array_filter($rawHosts))) {
            $errors['hosts'] = 'Enter host names only, such as www.example.com — no https:// or paths.';
        }

        // A domain answers for one site only.
        $mine = Sites::hostsOf(['hosts' => $hosts, 'url' => $url]);
        foreach (Sites::all() as $other) {
            if ($other['key'] === $key) {
                continue;
            }
            $clash = array_intersect($mine, Sites::hostsOf($other));
            if ($clash) {
                $errors[isset($errors['url']) ? 'hosts' : (in_array(strtolower((string) parse_url($url, PHP_URL_HOST)), $clash, true) ? 'url' : 'hosts')]
                    = implode(', ', $clash) . ' already belongs to ' . Sites::label($other) . '.';
                break;
            }
        }

        $database = $current['database'] ?? [];
        if (!$isPrimary) {
            $database = [
                'host' => $str('db_host', 255) ?: 'localhost',
                'port' => (int) ($in['db_port'] ?? 3306) ?: 3306,
                'database' => $str('db_name', 64),
                'username' => $str('db_user', 80),
                'password' => (string) ($in['db_pass'] ?? ''),
                'socket' => '',
            ];
            if ($current !== null && $database['password'] === '') {
                $database['password'] = (string) ($current['database']['password'] ?? '');
            }
            if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $database['database'])) {
                $errors['db_name'] = 'Enter the database name from your hosting panel.';
            }
            if ($database['username'] === '') {
                $errors['db_user'] = 'Enter the database user.';
            }
            if (!preg_match('/^[A-Za-z0-9.\-_:\[\]]+$/', $database['host'])) {
                $errors['db_host'] = 'Enter a host name such as localhost.';
            }
            if ($database['port'] < 1 || $database['port'] > 65535) {
                $errors['db_port'] = 'Enter a valid port (usually 3306).';
            }
            // Never two sites in one database.
            foreach (Sites::all() as $other) {
                if ($other['key'] !== $key && self::sameDatabase($other['database'], $database)) {
                    $errors['db_name'] = 'This database already holds ' . Sites::label($other) . '. Every site needs its own database.';
                    break;
                }
            }
        }

        if ($errors) {
            throw new ValidationException($errors);
        }
        return ['key' => $key, 'name' => $name, 'url' => $url, 'hosts' => $hosts, 'database' => $database];
    }

    /** @param array<string, mixed> $db */
    private static function open(array $db): PDO
    {
        try {
            return DB::connect(Sites::databaseConfig($db));
        } catch (PDOException $e) {
            throw ValidationException::with('db_host', Installer::connectionError($e));
        }
    }

    /** Empty, or already a site of this installation. @return bool true when empty */
    private static function assertUsable(PDO $pdo): bool
    {
        $tables = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn();
        if ($tables > 0 && !self::belongsHere($pdo)) {
            throw ValidationException::with('db_name', 'This database is not empty. Create a new, empty database for the site in your hosting panel.');
        }
        return $tables === 0;
    }

    /** The database carries this installation's key fingerprint. */
    private static function belongsHere(PDO $pdo): bool
    {
        $has = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settings'")->fetchColumn();
        if ($has === 0) {
            return false;
        }
        $raw = $pdo->query("SELECT data FROM settings WHERE `group` = '_install'")->fetchColumn();
        $stored = is_string($raw) ? (json_decode($raw, true)['key_check'] ?? '') : '';
        return is_string($stored) && $stored !== '' && hash_equals($stored, \App\Core\Crypto::hash('installation', 'key-check', 64));
    }

    /**
     * Tables, email templates and key fingerprint in the (active) site's
     * database; a fresh one also gets the corporate profile (one market
     * without invented contact details, sales modules off, the chosen theme).
     * A database re-attached from earlier keeps its own content and settings.
     */
    private static function prepare(string $name, string $theme, bool $fresh): void
    {
        Migrator::migrate();
        Permissions::sync();
        EmailTemplates::seed();
        Installation::storeKeyCheck();
        if ($fresh) {
            SiteProfile::corporate($name, $theme);
        }
    }

    /** The stored "sites" list, created from the single site when there is none yet. @return array<string, array<string, mixed>> */
    private static function registry(?string $without = null): array
    {
        $data = Installation::read();
        $sites = is_array($data['sites'] ?? null) && $data['sites'] !== []
            ? $data['sites']
            : [Sites::primary() => ['name' => (string) Settings::get('website', 'site_name', ''), 'hosts' => [], 'storage_dir' => '']];
        if ($without !== null) {
            unset($sites[$without]);
        }
        return $sites;
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $b */
    private static function sameDatabase(array $a, array $b): bool
    {
        $norm = static fn (array $d) => [
            in_array(strtolower((string) ($d['host'] ?? 'localhost')), ['localhost', '127.0.0.1', '::1'], true) ? 'local' : strtolower((string) ($d['host'] ?? '')),
            (int) ($d['port'] ?? 3306) ?: 3306,
            strtolower((string) ($d['database'] ?? '')),
        ];
        return $norm($a) === $norm($b);
    }
}
