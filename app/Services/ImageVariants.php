<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Smaller WebP copies of uploaded JPEG and PNG pictures, so a phone does not download a
 * 1600-pixel photo to show it 360 pixels wide.
 *
 * Each copy sits next to its original with the width in its name:
 * "2026/12/gate-1a2b3c.jpg" gets "2026/12/gate-1a2b3c-w480.webp", "-w960.webp", "-w1600.webp"
 * (only widths below the original's) plus one at the original's own width (at most 2400).
 * The original is never changed and stays the fallback. Pages list the copies in srcset
 * (see Ui::img), and the browser picks the one that fits the screen.
 *
 * Copies are made for files kept on this server (local storage) when they are uploaded, and
 * for earlier uploads with "php bin/console media:variants". Files on S3/R2 are served as
 * they are. Nothing here is required: without GD's WebP support, or for a picture GD cannot
 * read, pages simply use the original.
 */
final class ImageVariants
{
    /** Widths offered besides the original's own. */
    public const WIDTHS = [480, 960, 1600];
    /** Narrower pictures gain nothing from smaller copies. */
    public const MIN_WIDTH = 600;
    /** The widest copy made, even for a larger original. */
    public const MAX_WIDTH = 2400;
    private const QUALITY = 80;
    /** Pictures above this many pixels are left alone (GD holds about 5 bytes per pixel). */
    private const MAX_PIXELS = 30_000_000;

    /** @var array<string, list<array{0:int,1:string}>> srcset candidates by storage key, for this request */
    private static array $found = [];

    public static function supported(): bool
    {
        return function_exists('imagewebp') && function_exists('imagecreatefromjpeg') && function_exists('imagecreatefrompng');
    }

    /** The storage key of the copy of $key at $width pixels. */
    public static function key(string $key, int $width): string
    {
        return (string) preg_replace('/\.[a-z0-9]+$/', '', $key) . '-w' . $width . '.webp';
    }

    /** True for a key that is itself a copy (never make copies of copies). */
    public static function isVariant(string $key): bool
    {
        return (bool) preg_match('/-w\d{2,4}\.webp$/', $key);
    }

    /**
     * Make the copies of a locally stored JPEG or PNG. Returns the widths made (empty when the
     * file is not a suitable picture or the server cannot convert it).
     * @return list<int>
     */
    public static function make(string $key): array
    {
        if (!self::supported() || self::isVariant($key) || !preg_match('/\.(jpe?g|png)$/', $key)) {
            return [];
        }
        $file = Storage::localPath($key);
        if ($file === null) {
            return [];
        }
        $info = @getimagesize($file);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            return [];
        }
        [$w, $h] = $info;
        if ($w * $h > self::MAX_PIXELS) {
            return [];
        }
        $orientation = $info[2] === IMAGETYPE_JPEG ? self::jpegOrientation($file) : 1;
        if ($orientation >= 5) {
            [$w, $h] = [$h, $w]; // shown on its side: the displayed width is the stored height
        }
        if ($w < self::MIN_WIDTH) {
            return [];
        }
        $src = $info[2] === IMAGETYPE_JPEG ? @imagecreatefromjpeg($file) : @imagecreatefrompng($file);
        if ($src === false) {
            return [];
        }
        $made = [];
        try {
            $src = self::orient($src, $orientation);
            $dir = dirname($file);
            foreach (self::widthsFor($w) as $width) {
                $height = max(1, (int) round($h * $width / $w));
                $dst = imagecreatetruecolor($width, $height);
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                imagefill($dst, 0, 0, (int) imagecolorallocatealpha($dst, 0, 0, 0, 127));
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $width, $height, $w, $h);
                $target = $dir . '/' . basename(self::key($key, $width));
                $tmp = $target . '.tmp';
                if (imagewebp($dst, $tmp, self::QUALITY) && @rename($tmp, $target)) {
                    @chmod($target, 0644);
                    $made[] = $width;
                }
                @unlink($tmp);
                imagedestroy($dst);
            }
        } finally {
            imagedestroy($src);
        }
        unset(self::$found[$key]);
        return $made;
    }

    /** Remove the copies of $key (when the original is deleted or renamed). */
    public static function forget(string $key): void
    {
        if (self::isVariant($key) || !preg_match('/\.(jpe?g|png)$/', $key)) {
            return;
        }
        // Called before the original goes, but works when it is already gone too.
        $file = Storage::localPath($key) ?? rtrim((string) config('app.upload_dir'), '/') . '/' . $key;
        $stem = (string) preg_replace('/\.[a-z0-9]+$/', '', basename($file));
        foreach (glob(dirname($file) . '/' . $stem . '-w*.webp') ?: [] as $path) {
            if (preg_match('/^' . preg_quote($stem, '/') . '-w\d{2,4}\.webp$/', basename($path))) {
                @unlink($path);
            }
        }
        unset(self::$found[$key]);
    }

    /**
     * The copies of $key that exist, narrowest first, as [width, storage key] pairs. $width and
     * $height are the original's (either may be the displayed width of a rotated photo).
     * @return list<array{0:int,1:string}>
     */
    public static function existing(string $key, int $width, int $height): array
    {
        if (isset(self::$found[$key])) {
            return self::$found[$key];
        }
        $out = [];
        if (preg_match('/\.(jpe?g|png)$/', $key) && max($width, $height) >= self::MIN_WIDTH) {
            $file = Storage::localPath($key);
            if ($file !== null) {
                $dir = dirname($file);
                $widths = array_unique(array_merge(self::WIDTHS, [min($width, self::MAX_WIDTH), min($height, self::MAX_WIDTH)]));
                sort($widths);
                foreach ($widths as $w) {
                    $variantKey = self::key($key, $w);
                    if (is_file($dir . '/' . basename($variantKey))) {
                        $out[] = [$w, $variantKey];
                    }
                }
            }
        }
        return self::$found[$key] = $out;
    }

    /**
     * Make copies for every local JPEG/PNG of the current site that lacks them.
     * @return array{0:int,1:int} [pictures given copies, copies made]
     */
    public static function backfill(?callable $progress = null): array
    {
        $pictures = $copies = 0;
        $rows = \App\Core\DB::all("SELECT storage_key, width, height FROM media WHERE provider = 'local' AND deleted_at IS NULL AND mime_type IN ('image/jpeg', 'image/png') ORDER BY id");
        foreach ($rows as $row) {
            $key = (string) $row['storage_key'];
            if (self::existing($key, (int) $row['width'], (int) $row['height']) !== []) {
                continue;
            }
            $made = self::make($key);
            if ($made !== []) {
                $pictures++;
                $copies += count($made);
                if ($progress) {
                    $progress($key . '  ' . implode(', ', $made));
                }
            }
        }
        return [$pictures, $copies];
    }

    /** @return list<int> */
    private static function widthsFor(int $width): array
    {
        $widths = array_values(array_filter(self::WIDTHS, static fn (int $w) => $w < $width));
        $widths[] = min($width, self::MAX_WIDTH);
        return array_values(array_unique($widths));
    }

    /** Turn the picture the way its camera tag says it is shown (browsers do this for the original). */
    private static function orient(\GdImage $img, int $orientation): \GdImage
    {
        $rotate = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0;
        if ($rotate !== 0) {
            $turned = imagerotate($img, $rotate, 0);
            if ($turned !== false) {
                imagedestroy($img);
                $img = $turned;
            }
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($img, IMG_FLIP_HORIZONTAL);
        }
        return $img;
    }

    /** The EXIF orientation of a JPEG (1 = upright), read without the exif extension. */
    public static function jpegOrientation(string $file): int
    {
        $data = (string) @file_get_contents($file, false, null, 0, 131072);
        if (strncmp($data, "\xFF\xD8", 2) !== 0) {
            return 1;
        }
        $pos = 2;
        $len = strlen($data);
        while ($pos + 4 <= $len && $data[$pos] === "\xFF") {
            $marker = ord($data[$pos + 1]);
            $size = unpack('n', substr($data, $pos + 2, 2))[1];
            if ($marker === 0xDA || $size < 2) {
                break;
            }
            if ($marker === 0xE1 && substr($data, $pos + 4, 6) === "Exif\0\0") {
                $tiff = $pos + 10;
                $little = substr($data, $tiff, 2) === 'II';
                $u16 = static fn (int $at): int => (int) (unpack($little ? 'v' : 'n', substr($data, $at, 2))[1] ?? 0);
                $u32 = static fn (int $at): int => (int) (unpack($little ? 'V' : 'N', substr($data, $at, 4))[1] ?? 0);
                $ifd = $tiff + $u32($tiff + 4);
                if ($ifd + 2 > $len) {
                    return 1;
                }
                $count = $u16($ifd);
                for ($i = 0; $i < $count && $ifd + 2 + ($i + 1) * 12 <= $len; $i++) {
                    $entry = $ifd + 2 + $i * 12;
                    if ($u16($entry) === 0x0112) {
                        $value = $u16($entry + 8);
                        return $value >= 1 && $value <= 8 ? $value : 1;
                    }
                }
                return 1;
            }
            $pos += 2 + $size;
        }
        return 1;
    }
}
