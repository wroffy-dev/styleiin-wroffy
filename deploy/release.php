<?php

declare(strict_types=1);

/*
 * Builds the ZIP that is uploaded to the hosting account.
 *
 *   php deploy/release.php [out.zip]
 *
 * It holds the application only:
 *  - no installation file, uploads, logs, sessions, cache or backups (the
 *    empty storage folders and their protection files are kept);
 *  - the websites' content (deploy/site-packages), which is loaded during the
 *    installation or in Admin → Sites; no built packages;
 *  - no tests, internal docs or CI files;
 *  - no dotfiles except the .htaccess / .user.ini files the server needs.
 *
 * The files sit at the root of the ZIP, so extracting it in a folder gives that
 * folder app/, public/, storage/ … directly. After writing, the ZIP is read back
 * and refused if anything private slipped in.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
$out = $argv[1] ?? $root . '/deploy/dist/styleiin-release-' . date('Ymd-His') . '.zip';

/** Paths (relative, with /) that are left out, with everything under them. */
const SKIP = [
    '.git', '.github', '.gitignore', '.phpunit.cache', 'tests', 'docs', 'deploy/site-packages/dist', 'deploy/dist',
    'storage/installed.php', 'storage/install.lock', 'storage/sites',
];
/** Storage folders that ship empty (only their .gitkeep). */
const EMPTY_DIRS = ['storage/uploads', 'storage/logs', 'storage/cache', 'storage/backups', 'storage/sessions'];
/** The only dotfiles that ship. */
const DOTFILES = ['.htaccess', '.user.ini', '.gitkeep'];
/** Refused in the finished ZIP whatever the reason they got in. */
const FORBIDDEN = '#(^|/)(installed\.php|install\.lock|\.env[^/]*|\.git/|[^/]+\.log|backup-[^/]+\.zip|dev-credentials[^/]*|\.devpw)$|^(?!database/migrations/).*\.sql$|^storage/(sites|uploads|backups|logs|sessions|cache)/(?!\.gitkeep$)#';

$keep = static function (string $rel): bool {
    foreach (SKIP as $s) {
        if ($rel === $s || str_starts_with($rel, $s . '/')) {
            return false;
        }
    }
    foreach (EMPTY_DIRS as $d) {
        if (str_starts_with($rel, $d . '/')) {
            return basename($rel) === '.gitkeep';
        }
    }
    $name = basename($rel);
    if ($name[0] === '.' && !in_array($name, DOTFILES, true)) {
        return false;
    }
    return !in_array($name, ['.DS_Store', 'Thumbs.db'], true) && !str_ends_with($name, '.log');
};

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    /** @var SplFileInfo $file */
    if (!$file->isFile()) {
        continue;
    }
    $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    if ($keep($rel)) {
        $files[$rel] = $file->getPathname();
    }
}
ksort($files);
foreach (['public/index.php', 'public/.htaccess', 'public/.user.ini', '.htaccess', 'storage/.htaccess', 'bin/console', 'app/bootstrap.php'] as $must) {
    if (!isset($files[$must])) {
        fwrite(STDERR, "Missing $must: is this the project folder?\n");
        exit(1);
    }
}

if (!is_dir(dirname($out)) && !mkdir(dirname($out), 0755, true)) {
    fwrite(STDERR, 'Cannot create ' . dirname($out) . "\n");
    exit(1);
}
$zip = new ZipArchive();
if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Cannot write $out\n");
    exit(1);
}
foreach ($files as $rel => $path) {
    $zip->addFile($path, $rel);
}
$zip->close();

// Read it back: nothing private, and the empty storage folders are there.
$zip->open($out);
$names = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $names[] = (string) $zip->getNameIndex($i);
}
$zip->close();
$bad = array_values(preg_grep(FORBIDDEN, $names) ?: []);
$missing = array_values(array_filter(EMPTY_DIRS, static fn (string $d) => !in_array($d . '/.gitkeep', $names, true)));
if ($bad || $missing) {
    @unlink($out);
    fwrite(STDERR, 'Refused: ' . implode(', ', array_merge($bad, array_map(static fn ($d) => "$d/ missing", $missing))) . "\n");
    exit(1);
}

printf("%d files, %s KB → %s\nSHA-256 %s\n", count($names), number_format(filesize($out) / 1024), $out, hash_file('sha256', $out));
