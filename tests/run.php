<?php

declare(strict_types=1);

/*
 * Dependency-free test runner.
 *
 *   php tests/run.php            unit + integration
 *   php tests/run.php unit       unit tests only (no database needed)
 *
 * Integration tests connect with the installed site's database login and use
 * the database "<site database>_test". It is wiped and migrated at the start of the run —
 * never point it at real data.
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\DB;
use App\Core\Session;

// A test run must never register fake sites (localhost, *.test) with the real Wroffy portal.
App\Services\Wroffy::$enabled = false;

$GLOBALS['__tests'] = [];
$GLOBALS['__assertions'] = 0;

function test(string $name, callable $fn): void
{
    $GLOBALS['__tests'][] = [$name, $fn];
}

final class AssertionFailed extends RuntimeException
{
}

function assert_same(mixed $expected, mixed $actual, string $message = ''): void
{
    $GLOBALS['__assertions']++;
    if ($expected !== $actual) {
        throw new AssertionFailed(($message ? "$message\n" : '') . 'Expected ' . var_export($expected, true) . "\n     got " . var_export($actual, true));
    }
}

function assert_true(mixed $value, string $message = 'Expected true'): void
{
    assert_same(true, (bool) $value, $message);
}

function assert_false(mixed $value, string $message = 'Expected false'): void
{
    assert_same(false, (bool) $value, $message);
}

function assert_contains(string $needle, string $haystack, string $message = ''): void
{
    $GLOBALS['__assertions']++;
    if (!str_contains($haystack, $needle)) {
        throw new AssertionFailed(($message ? "$message\n" : '') . "Expected to find '$needle' in:\n" . mb_substr($haystack, 0, 500));
    }
}

function assert_not_contains(string $needle, string $haystack, string $message = ''): void
{
    $GLOBALS['__assertions']++;
    if (str_contains(strtolower($haystack), strtolower($needle))) {
        throw new AssertionFailed(($message ? "$message\n" : '') . "Did not expect '$needle' in:\n" . mb_substr($haystack, 0, 500));
    }
}

/** @param class-string<Throwable> $class */
function assert_throws(string $class, callable $fn, string $message = ''): Throwable
{
    $GLOBALS['__assertions']++;
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }
        throw new AssertionFailed("Expected $class, got " . $e::class . ': ' . $e->getMessage());
    }
    throw new AssertionFailed($message ?: "Expected $class to be thrown");
}

$suite = $argv[1] ?? 'all';
Config::set('app.env', 'testing');
Config::set('app.debug', false);
if (strlen((string) config('app.key')) < 16) {
    Config::set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
}
Session::useMemory();

// Tests upload files and make backups in the primary site's real folders. Note what is
// there now and remove whatever the run adds, even if it stops half way.
$__storage = [BASE_PATH . '/storage/uploads', BASE_PATH . '/storage/backups'];
$__listFiles = static function (array $roots): array {
    $files = [];
    foreach ($roots as $root) {
        if (!is_dir($root)) {
            continue;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $files[$f->getPathname()] = $f->isDir();
        }
    }
    return $files;
};
$__before = $__listFiles($__storage);
register_shutdown_function(static function () use ($__storage, $__listFiles, $__before): void {
    foreach ($__listFiles($__storage) as $path => $isDir) {
        if (!isset($__before[$path])) {
            $isDir ? @rmdir($path) : @unlink($path);
        }
    }
});

foreach (glob(__DIR__ . '/unit/*Test.php') ?: [] as $file) {
    require $file;
}

if ($suite !== 'unit') {
    if (!App\Core\Installation::installed()) {
        fwrite(STDERR, "Install the site first (open it in a browser) so the tests know the database login.\nRun with 'unit' to skip integration tests.\n");
        exit(1);
    }
    if (App\Core\Sites::multi()) {
        // The tests expect one site. Run them against a copy of this installation
        // without its other sites (MultiSiteTest sets up its own).
        $single = App\Core\Installation::read();
        unset($single['sites'], $single['primary']);
        $GLOBALS['__installation_file'] = BASE_PATH . '/storage/cache/tests-single-site-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($GLOBALS['__installation_file'], '<?php return ' . var_export($single, true) . ";\n", LOCK_EX);
        register_shutdown_function(static fn () => @unlink($GLOBALS['__installation_file']));
        App\Core\Installation::useFile($GLOBALS['__installation_file']);
    }
    $db = config('database.database') . '_test';
    Config::set('database.database', $db);
    DB::setPdo(null);
    try {
        DB::pdo();
    } catch (Throwable $e) {
        fwrite(STDERR, "Cannot connect to the test database \"$db\": {$e->getMessage()}\nRun with 'unit' to skip integration tests.\n");
        exit(1);
    }
    require __DIR__ . '/integration/bootstrap.php';
    fresh_test_database();
    foreach (glob(__DIR__ . '/integration/*Test.php') ?: [] as $file) {
        require $file;
    }
}

$passed = 0;
$failed = [];
$start = microtime(true);
foreach ($GLOBALS['__tests'] as [$name, $fn]) {
    App\Core\Auth::reset();
    App\Services\Settings::flush();
    App\Services\Countries::reset();
    App\Services\Forms::clearCache();
    try {
        $fn();
        $passed++;
        fwrite(STDOUT, '.');
    } catch (Throwable $e) {
        $failed[] = [$name, $e];
        fwrite(STDOUT, 'F');
    }
}
fwrite(STDOUT, "\n\n");
foreach ($failed as [$name, $e]) {
    fwrite(STDOUT, "✗ $name\n  " . str_replace("\n", "\n  ", $e->getMessage()) . "\n  at " . $e->getFile() . ':' . $e->getLine() . "\n\n");
}
fwrite(STDOUT, sprintf("%d passed, %d failed, %d assertions in %.2fs\n", $passed, count($failed), $GLOBALS['__assertions'], microtime(true) - $start));
exit($failed ? 1 : 0);
