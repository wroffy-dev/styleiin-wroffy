<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Several websites from one installation, each with its own database.
 *
 * The registry lives in storage/installed.php next to the rest of the
 * installation values:
 *
 *   'primary' => 'main',
 *   'sites'   => ['main'  => ['name' => '…', 'hosts' => [...], 'storage_dir' => ''],
 *                 'india' => ['name' => '…', 'url' => 'https://…', 'hosts' => [...],
 *                             'database' => [...], 'storage_dir' => 'sites/india']]
 *
 * The primary site's address and database are the installation's own
 * top-level 'url' and 'database', so an installation without 'sites' is simply
 * one site called "main" and behaves exactly as before.
 *
 * Who is who:
 *  - the domain of a public request picks the site (resolve before any query);
 *  - the admin, sign-in and MFA answer only on the primary site's domains;
 *  - staff accounts, roles, sessions and sign-in live in the primary database.
 *    Every other site database keeps a copy of users, roles and permissions
 *    (with the same ids, without password hashes or MFA secrets) because
 *    its content refers to them; replicateIdentity() keeps the copies current;
 *  - user_sites (in the primary database) says which sites a staff member may
 *    work on. Super Admin may work on all of them.
 */
final class Sites
{
    public const KEY_PATTERN = '/^[a-z][a-z0-9-]{1,30}$/';
    public const SESSION_KEY = 'admin_site';

    /** Tables copied from the primary database into every other site database. */
    private const IDENTITY = ['permissions', 'roles', 'users', 'role_permissions', 'user_sites'];

    /** Columns never copied out of the primary database. */
    private const SECRET_USER_COLUMNS = ['password_hash', 'two_factor_secret', 'two_factor_pending', 'two_factor_last_step'];

    private static ?string $active = null;

    /** @var array<string, PDO> extra connections to sites other than the active one */
    private static array $connections = [];

    // --- registry -------------------------------------------------------------------

    /** True once more than one site is registered (the "sites" list exists). */
    public static function multi(): bool
    {
        $sites = Installation::read()['sites'] ?? null;
        return is_array($sites) && $sites !== [];
    }

    public static function primary(): string
    {
        $key = Installation::read()['primary'] ?? 'main';
        return is_string($key) && preg_match(self::KEY_PATTERN, $key) ? $key : 'main';
    }

    /**
     * @return array<string, array{key:string, name:string, url:string, hosts:list<string>,
     *                             database:array<string,mixed>, storage_dir:string, primary:bool}>
     */
    public static function all(): array
    {
        $data = Installation::read();
        $primary = self::primary();
        $raw = self::multi() ? (array) $data['sites'] : [$primary => ['storage_dir' => '']];
        $out = [];
        foreach ($raw as $key => $s) {
            if (!is_string($key) || !preg_match(self::KEY_PATTERN, $key) || !is_array($s)) {
                continue;
            }
            $isPrimary = $key === $primary;
            $out[$key] = [
                'key' => $key,
                'name' => (string) ($s['name'] ?? ''),
                'url' => rtrim((string) ($isPrimary ? ($data['url'] ?? '') : ($s['url'] ?? '')), '/'),
                'hosts' => self::cleanHosts((array) ($s['hosts'] ?? [])),
                'database' => (array) ($isPrimary ? ($data['database'] ?? []) : ($s['database'] ?? [])),
                'storage_dir' => self::cleanStorageDir($s['storage_dir'] ?? null, $key),
                'primary' => $isPrimary,
            ];
        }
        if (!isset($out[$primary])) {
            // A damaged registry must never lose the primary site.
            $out = [$primary => [
                'key' => $primary, 'name' => '', 'url' => rtrim((string) ($data['url'] ?? ''), '/'), 'hosts' => [],
                'database' => (array) ($data['database'] ?? []), 'storage_dir' => '', 'primary' => true,
            ]] + $out;
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /** The site whose name to show: the registry name, else the host of its address. */
    public static function label(array $site): string
    {
        return $site['name'] !== '' ? $site['name'] : ((string) parse_url($site['url'], PHP_URL_HOST) ?: $site['key']);
    }

    // --- which site is this request for ---------------------------------------------

    /** Every host name a site answers on: its list, its address and the www / bare twin of that. @return list<string> */
    public static function hostsOf(array $site): array
    {
        $hosts = $site['hosts'];
        $main = strtolower((string) parse_url($site['url'], PHP_URL_HOST));
        if ($main !== '') {
            $hosts[] = $main;
            $hosts[] = str_starts_with($main, 'www.') ? substr($main, 4) : 'www.' . $main;
        }
        return array_values(array_unique($hosts));
    }

    /** The site for a Host header, or null when no site answers on it. */
    public static function forHost(string $host): ?string
    {
        $host = strtolower(trim($host));
        $host = preg_replace('/:\d+$/', '', $host) ?? $host;
        if (!self::multi()) {
            return self::primary();
        }
        foreach (self::all() as $key => $site) {
            if (in_array($host, self::hostsOf($site), true)) {
                return $key;
            }
        }
        // Local development, health checks by IP: the primary site.
        if (in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true)) {
            return self::primary();
        }
        return null;
    }

    public static function current(): string
    {
        return self::$active ?? self::primary();
    }

    public static function isPrimary(): bool
    {
        return self::current() === self::primary();
    }

    /**
     * Point the database connection, site address and storage folders at a
     * site, and forget everything cached from the previous one. A no-op when
     * the site is already active.
     */
    public static function activate(string $key): void
    {
        if ($key === self::current()) {
            return;
        }
        $site = self::get($key) ?? throw new RuntimeException('Unknown site.');
        [$uploads, $backups] = self::dirs($site);
        Config::set('database', self::databaseConfig($site['database']));
        Config::set('app.url', $site['url']);
        Config::set('app.site', $key);
        Config::set('app.upload_dir', $uploads);
        Config::set('app.backup_dir', $backups);
        DB::setPdo(null);
        self::$active = $key;
        self::flushCaches();
    }

    /** Back to "nothing switched yet" (tests, and after the registry changes). */
    public static function reset(): void
    {
        self::$active = null;
        self::$connections = [];
    }

    /**
     * After the installation file is rewritten (Config reloads the primary
     * site's values), put the active site's values back so the rest of the
     * request keeps working on the same site.
     */
    public static function reapply(): void
    {
        self::$connections = [];
        $key = self::$active;
        if ($key === null || $key === self::primary() || !($site = self::get($key))) {
            return;
        }
        [$uploads, $backups] = self::dirs($site);
        Config::set('database', self::databaseConfig($site['database']));
        Config::set('app.url', $site['url']);
        Config::set('app.site', $key);
        Config::set('app.upload_dir', $uploads);
        Config::set('app.backup_dir', $backups);
    }

    /**
     * Run $task once for every site (or the listed ones) with that site
     * active, then go back to the site that was active before. A failure on
     * one site does not stop the others; it is returned as the exception.
     *
     * @template T
     * @param callable(string): T $task receives the site key
     * @param list<string>|null $only
     * @return array<string, T|Throwable>
     */
    public static function each(callable $task, ?array $only = null): array
    {
        $back = self::current();
        $out = [];
        try {
            foreach (array_keys(self::all()) as $key) {
                if ($only !== null && !in_array($key, $only, true)) {
                    continue;
                }
                try {
                    self::activate($key);
                    $out[$key] = $task($key);
                } catch (Throwable $e) {
                    $out[$key] = $e;
                }
            }
        } finally {
            self::activate($back);
        }
        return $out;
    }

    /**
     * Apply pending migrations to every site database, then bring the staff
     * copies up to date (new identity columns included).
     *
     * @param (callable(string $site, string $migration): void)|null $onApplied
     * @return array<string, list<string>|Throwable> applied migrations per site
     */
    public static function migrateAll(?callable $onApplied = null): array
    {
        $result = self::each(static function (string $key) use ($onApplied): array {
            $applied = Migrator::migrate($onApplied ? static fn (string $name) => $onApplied($key, $name) : null);
            Permissions::sync();
            return $applied;
        });
        if (self::multi() && !(($result[self::primary()] ?? null) instanceof Throwable)) {
            self::replicateIdentity();
        }
        return $result;
    }

    /** @return array{0:string,1:string} upload and backup folders of a site */
    public static function dirs(array $site): array
    {
        if ($site['storage_dir'] === '') {
            return [BASE_PATH . '/storage/uploads', BASE_PATH . '/storage/backups'];
        }
        $root = BASE_PATH . '/storage/' . $site['storage_dir'];
        foreach ([$root . '/uploads', $root . '/backups'] as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }
        return [$root . '/uploads', $root . '/backups'];
    }

    // --- admin ----------------------------------------------------------------------

    /**
     * Addresses that always run on the primary database: sign-in, MFA, the
     * staff member's own profile, staff and roles, and the sites screen.
     */
    public static function isIdentityPath(string $path): bool
    {
        $login = (string) config('app.login_path');
        if ($path === $login || str_starts_with($path, '/auth/')) {
            return true;
        }
        foreach (['/admin/staff', '/admin/profile', '/admin/sites'] as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }
        return false;
    }

    /** Keys of the sites a staff member may work on, in registry order. @return list<string> */
    public static function accessFor(array $user): array
    {
        $all = array_keys(self::all());
        if (!self::multi() || ($user['role_slug'] ?? '') === 'super-admin') {
            return $all;
        }
        $granted = self::primaryPdo()->prepare('SELECT site_key FROM user_sites WHERE user_id = ?');
        $granted->execute([(int) $user['id']]);
        $keys = $granted->fetchAll(PDO::FETCH_COLUMN) ?: [];
        return array_values(array_intersect($all, array_map('strval', $keys)));
    }

    /** The site an admin request works on: the one chosen in the switcher if allowed, else the first allowed. */
    public static function adminSite(array $user): ?string
    {
        $keys = self::accessFor($user);
        $chosen = Session::get(self::SESSION_KEY);
        if (is_string($chosen) && in_array($chosen, $keys, true)) {
            return $chosen;
        }
        if (in_array(self::primary(), $keys, true)) {
            return self::primary();
        }
        return $keys[0] ?? null;
    }

    // --- staff copies ----------------------------------------------------------------

    /**
     * Copy staff accounts, roles, permissions and site access from the primary
     * database into every other site database (or only $only). Password hashes
     * and MFA secrets are not copied.
     *
     * @return list<string> the sites updated
     */
    public static function replicateIdentity(?string $only = null): array
    {
        if (!self::multi()) {
            return [];
        }
        $src = self::primaryPdo();
        $rows = [];
        foreach (self::IDENTITY as $table) {
            $rows[$table] = $src->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC);
        }
        foreach ($rows['users'] as &$user) {
            foreach (self::SECRET_USER_COLUMNS as $col) {
                if (array_key_exists($col, $user)) {
                    $user[$col] = null;
                }
            }
        }
        unset($user);

        $done = [];
        foreach (self::all() as $key => $site) {
            if ($site['primary'] || ($only !== null && $key !== $only)) {
                continue;
            }
            self::copyIdentity(self::connection($key), $rows);
            $done[] = $key;
        }
        return $done;
    }

    /** @param array<string, list<array<string, mixed>>> $rows */
    private static function copyIdentity(PDO $dst, array $rows): void
    {
        $userIds = array_map(static fn ($u) => (int) $u['id'], $rows['users']);
        $dst->beginTransaction();
        try {
            // Accounts that no longer exist go first, with foreign keys on, so
            // the content that pointed at them is updated by its own rules.
            $existing = $dst->query('SELECT id FROM users')->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $gone = array_values(array_diff(array_map('intval', $existing), $userIds));
            if ($gone) {
                $dst->prepare('DELETE FROM users WHERE id IN (' . implode(',', array_fill(0, count($gone), '?')) . ')')->execute($gone);
            }
            // The rest is a straight copy of a consistent source.
            $dst->exec('SET FOREIGN_KEY_CHECKS=0');
            foreach (['role_permissions', 'user_sites', 'roles', 'permissions'] as $table) {
                $dst->exec('DELETE FROM `' . $table . '`');
            }
            // Free every email first so accounts that swapped addresses cannot collide.
            $dst->exec("UPDATE users SET email = CONCAT('~sync-', id)");
            foreach (['permissions', 'roles', 'role_permissions', 'user_sites'] as $table) {
                self::insertRows($dst, $table, $rows[$table], false);
            }
            self::insertRows($dst, 'users', $rows['users'], true);
            $dst->exec('SET FOREIGN_KEY_CHECKS=1');
            $dst->commit();
        } catch (Throwable $e) {
            $dst->rollBack();
            $dst->exec('SET FOREIGN_KEY_CHECKS=1');
            throw $e;
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private static function insertRows(PDO $dst, string $table, array $rows, bool $upsert): void
    {
        if ($rows === []) {
            return;
        }
        $cols = array_keys($rows[0]);
        foreach ($cols as $col) {
            if (!preg_match('/^[a-z_][a-z0-9_]*$/', $col)) {
                throw new RuntimeException('Unexpected column name.');
            }
        }
        $quoted = array_map(static fn ($c) => '`' . $c . '`', $cols);
        $sql = 'INSERT INTO `' . $table . '` (' . implode(',', $quoted) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
        if ($upsert) {
            $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(',', array_map(static fn ($c) => $c . '=VALUES(' . $c . ')', array_diff($quoted, ['`id`'])));
        }
        $stmt = $dst->prepare($sql);
        foreach ($rows as $row) {
            $stmt->execute(array_values($row));
        }
    }

    // --- connections ------------------------------------------------------------------

    /** The primary database, whichever site is active. */
    public static function primaryPdo(): PDO
    {
        return self::isPrimary() ? DB::pdo() : self::connection(self::primary());
    }

    /** A connection to any site; the active site's shared connection when it is the active one. */
    public static function connection(string $key): PDO
    {
        if ($key === self::current()) {
            return DB::pdo();
        }
        $site = self::get($key) ?? throw new RuntimeException('Unknown site.');
        return self::$connections[$key] ??= DB::connect(self::databaseConfig($site['database']));
    }

    /** @param array<string, mixed> $db @return array<string, mixed> */
    public static function databaseConfig(array $db): array
    {
        return [
            'host' => (string) ($db['host'] ?? 'localhost'),
            'port' => (int) ($db['port'] ?? 3306) ?: 3306,
            'database' => (string) ($db['database'] ?? ''),
            'username' => (string) ($db['username'] ?? ''),
            'password' => (string) ($db['password'] ?? ''),
            'socket' => (string) ($db['socket'] ?? ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
        ];
    }

    // --- helpers ------------------------------------------------------------------------

    /** Every per-site cache in the application. */
    private static function flushCaches(): void
    {
        \App\Services\Settings::flush();
        \App\Services\Countries::reset();
        \App\Services\Content::flush();
        \App\Services\Forms::clearCache();
        \App\Services\SiteContext::reset();
        \App\Builder\Chrome::reset();
    }

    /** @param array<int|string, mixed> $hosts @return list<string> */
    public static function cleanHosts(array $hosts): array
    {
        $out = [];
        foreach ($hosts as $h) {
            $h = strtolower(trim((string) $h));
            if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $h)) {
                $out[] = $h;
            }
        }
        return array_values(array_unique($out));
    }

    private static function cleanStorageDir(mixed $dir, string $key): string
    {
        if ($dir === '') {
            return '';
        }
        return is_string($dir) && preg_match('#^sites/[a-z][a-z0-9-]{1,30}$#', $dir) ? $dir : 'sites/' . $key;
    }
}
