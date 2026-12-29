<?php

declare(strict_types=1);

/*
 * deploy/release.php: the ZIP uploaded to the hosting account holds the
 * application only, never an installation, uploads, backups or test files.
 */

test('the release ZIP holds the application and nothing private', function (): void {
    $zip = sys_get_temp_dir() . '/release-test-' . bin2hex(random_bytes(4)) . '.zip';
    // Something private sitting in the working copy must stay out.
    $planted = BASE_PATH . '/storage/logs/release-test.log';
    file_put_contents($planted, 'x');
    try {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/deploy/release.php') . ' ' . escapeshellarg($zip) . ' 2>&1', $out, $code);
        assert_same(0, $code, implode("\n", $out));
        $archive = new ZipArchive();
        assert_true($archive->open($zip) === true);
        $names = [];
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $names[] = (string) $archive->getNameIndex($i);
        }
        $archive->close();

        foreach (['public/index.php', 'public/.htaccess', 'public/.user.ini', '.htaccess', 'storage/.htaccess', 'bin/console',
            'app/bootstrap.php', 'database/migrations/0012_remove_cookie_consent.sql', 'storage/uploads/.gitkeep', 'storage/sessions/.gitkeep',
            'deploy/site-packages/helpers.php', 'deploy/site-packages/styleiin.com/package.php', 'deploy/site-packages/styleiingroup.com/package.php',
            'deploy/site-packages/shypl.in/package.php'] as $must) {
            assert_true(in_array($must, $names, true), "$must is in the release");
        }
        foreach ($names as $n) {
            assert_true(!preg_match('#^(tests|docs|\.git|\.github|deploy/site-packages/dist|deploy/dist|storage/sites)(/|$)#', $n), "$n is left out");
            assert_true(!in_array($n, ['storage/installed.php', 'storage/install.lock', '.gitignore'], true), "$n is left out");
            assert_true(!str_ends_with($n, '.log') && !preg_match('#^storage/(uploads|logs|cache|backups|sessions)/(?!\.gitkeep$)#', $n), "$n is left out");
        }
    } finally {
        @unlink($planted);
        @unlink($zip);
    }
});
