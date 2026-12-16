<?php

declare(strict_types=1);

use App\Cms\Ui;
use App\Core\Config;
use App\Services\ImageVariants;
use App\Services\Storage;
use App\Services\Uploads;

/** Run $body with uploads going to a fresh temporary folder, removed afterwards. */
$withUploadDir = static function (callable $body): void {
    $before = config('app.upload_dir');
    $dir = sys_get_temp_dir() . '/variants-' . bin2hex(random_bytes(4));
    mkdir($dir, 0755, true);
    Config::set('app.upload_dir', $dir);
    try {
        $body($dir);
    } finally {
        Config::set('app.upload_dir', $before);
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
};

/** A JPEG of the given size in a temp file (a gradient, so it is a real photo-like picture). */
$jpeg = static function (int $w, int $h, string $exif = ''): string {
    $img = imagecreatetruecolor($w, $h);
    for ($x = 0; $x < $w; $x += 8) {
        imagefilledrectangle($img, $x, 0, $x + 7, $h - 1, (int) imagecolorallocate($img, $x % 256, 90, 200 - $x % 200));
    }
    ob_start();
    imagejpeg($img, null, 85);
    $bytes = (string) ob_get_clean();
    imagedestroy($img);
    if ($exif !== '') {
        $bytes = "\xFF\xD8" . $exif . substr($bytes, 2);
    }
    $tmp = (string) tempnam(sys_get_temp_dir(), 'jpg');
    file_put_contents($tmp, $bytes);
    return $tmp;
};

test('a photo upload gets smaller WebP copies, and pages offer them in srcset', function () use ($withUploadDir, $jpeg): void {
    if (!ImageVariants::supported()) {
        return; // this PHP has no WebP in GD: pages keep the original, nothing to check
    }
    $withUploadDir(function () use ($jpeg): void {
        $tmp = $jpeg(1200, 800);
        $row = Uploads::store(['name' => 'gate.jpg', 'tmp_name' => $tmp, 'size' => filesize($tmp), 'error' => 0], null);
        $key = (string) $row['storage_key'];
        foreach ([480, 960, 1200] as $w) {
            $file = Storage::localPath(ImageVariants::key($key, $w));
            assert_true($file !== null, "a $w px copy is stored next to the original");
            assert_same($w, getimagesize((string) $file)[0], 'the copy is as wide as its name says');
            assert_same('image/webp', getimagesize((string) $file)['mime']);
        }
        assert_same(null, Storage::localPath(ImageVariants::key($key, 1600)), 'no copy wider than the original');

        $lazy = Ui::img('/media/' . $key, 'Gate');
        assert_contains('srcset="/media/' . ImageVariants::key($key, 480) . ' 480w, ', $lazy);
        assert_contains(ImageVariants::key($key, 1200) . ' 1200w"', $lazy);
        assert_contains('sizes="auto, (max-width: 900px) 100vw, 60vw"', $lazy, 'a lazy picture is measured where it lands');
        assert_contains('src="/media/' . $key . '"', $lazy, 'the original stays the fallback');
        assert_contains('sizes="100vw"', Ui::img('/media/' . $key, 'Gate', '', false), 'the hero picture is full width');
        assert_same(1, substr_count(Ui::img('/media/' . $key, 'Gate', '', true, ' srcset="/x.webp 10w"'), 'srcset='), "a caller's own srcset is not doubled");

        Storage::delete('local', $key);
        assert_same(null, Storage::localPath(ImageVariants::key($key, 480)), 'deleting the original deletes its copies');
    });
});

test('small pictures, copies of copies and S3 keys get no copies', function () use ($withUploadDir, $jpeg): void {
    if (!ImageVariants::supported()) {
        return;
    }
    $withUploadDir(function () use ($jpeg): void {
        $tmp = $jpeg(400, 300);
        $row = Uploads::store(['name' => 'icon.jpg', 'tmp_name' => $tmp, 'size' => filesize($tmp), 'error' => 0], null);
        assert_same([], ImageVariants::make((string) $row['storage_key']), 'narrower than 600 px: nothing to gain');
        assert_not_contains('srcset=', Ui::img((string) $row['url'], 'Icon'));
        assert_true(ImageVariants::isVariant('2026/12/gate-1a2b-w960.webp'));
        assert_same([], ImageVariants::make('2026/12/gate-1a2b-w960.webp'));
        assert_same([], ImageVariants::make('2026/12/not-here.jpg'), 'a missing file is skipped quietly');
    });
});

test('a photo the camera tagged as turned is copied the way browsers show it', function () use ($withUploadDir, $jpeg): void {
    if (!ImageVariants::supported()) {
        return;
    }
    // A minimal EXIF block (big-endian TIFF) holding Orientation = 6: shown turned 90° clockwise.
    $tiff = "MM\x00\x2A\x00\x00\x00\x08" . "\x00\x01" . "\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00" . "\x00\x00\x00\x00";
    $payload = "Exif\x00\x00" . $tiff;
    $exif = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
    $withUploadDir(function () use ($jpeg, $exif): void {
        $tmp = $jpeg(1000, 700, $exif);
        assert_same(6, ImageVariants::jpegOrientation($tmp));
        $row = Uploads::store(['name' => 'turned.jpg', 'tmp_name' => $tmp, 'size' => filesize($tmp), 'error' => 0], null);
        $key = (string) $row['storage_key'];
        $copy = Storage::localPath(ImageVariants::key($key, 700));
        assert_true($copy !== null, 'the full-size copy is as wide as the picture is shown (its stored height)');
        [$w, $h] = getimagesize((string) $copy);
        assert_same([700, 1000], [$w, $h], 'the copy is upright');
        $plain = $jpeg(800, 600);
        assert_same(1, ImageVariants::jpegOrientation($plain), 'no EXIF: upright');
    });
});
