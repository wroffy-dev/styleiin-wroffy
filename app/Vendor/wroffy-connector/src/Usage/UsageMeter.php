<?php

namespace Wroffy\Connector\Usage;

/**
 * Measures what the portal shows under "Storage & traffic" for a site.
 *
 *   $meter = new UsageMeter([
 *       'work_dir' => __DIR__.'/storage/wroffy',      // private, writable
 *       'root'     => __DIR__,                         // the site's files
 *       'uploads'  => __DIR__.'/public/uploads',       // optional, counted separately (and inside root)
 *       'pdo'      => $pdo,                            // optional, for the database size
 *   ]);
 *   $meter->hit(strlen($html));   // once per page view, after the response was sent
 *   $meter->collect();            // what the heartbeat sends (cheap: folder sizes are cached for a day)
 *
 * Traffic counting is one small file per day (append-free: a locked read-modify-write
 * of two numbers), so it costs well under a millisecond per page view.
 */
class UsageMeter
{
    /** Files are walked at most this often; the walk also stops after a few seconds on huge sites. */
    private const SIZE_TTL = 86400;
    private const WALK_SECONDS = 4.0;
    private const KEEP_DAYS = 35;

    /** @var array */
    private $config;

    public function __construct(array $config)
    {
        if (empty($config['work_dir'])) {
            throw new \InvalidArgumentException("UsageMeter: 'work_dir' is required.");
        }
        $this->config = $config + ['root' => null, 'uploads' => null, 'pdo' => null, 'exclude' => []];
    }

    /**
     * Count one page view of $bytes. Requests from bots, health checks and
     * non-GET methods are skipped so the numbers mean "people looking at pages".
     */
    public function hit(int $bytes = 0, ?array $server = null): void
    {
        $server = $server ?? $_SERVER;
        if (PHP_SAPI === 'cli' || strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
            return;
        }
        if (self::isBot((string) ($server['HTTP_USER_AGENT'] ?? ''))) {
            return;
        }

        $dir = $this->trafficDir();
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            return;
        }
        $file = $dir.'/'.gmdate('Y-m-d').'.txt';
        $fh = @fopen($file, 'c+');
        if (! $fh) {
            return;
        }
        if (flock($fh, LOCK_EX)) {
            [$views, $total] = self::parse((string) stream_get_contents($fh));
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, ($views + 1).' '.($total + max(0, $bytes)));
            fflush($fh);
            flock($fh, LOCK_UN);
        }
        fclose($fh);
    }

    /** The `usage` block of a heartbeat. */
    public function collect(): array
    {
        $days = $this->days();
        $today = gmdate('Y-m-d');
        $since30 = gmdate('Y-m-d', time() - 29 * 86400);
        $views30 = $bytes30 = 0;
        foreach ($days as $d) {
            if ($d['day'] >= $since30) {
                $views30 += $d['views'];
                $bytes30 += $d['bandwidth_bytes'];
            }
        }
        $todayRow = $days[$today] ?? ['views' => 0, 'bandwidth_bytes' => 0];
        $root = $this->config['root'];

        $usage = $this->sizes() + [
            'views_24h' => $todayRow['views'],
            'views_30d' => $views30,
            'bandwidth_24h' => $todayRow['bandwidth_bytes'],
            'bandwidth_30d' => $bytes30,
            'days' => array_values($days),
        ];
        if ($root && is_dir($root)) {
            $free = @disk_free_space($root);
            $total = @disk_total_space($root);
            if ($free !== false && $total) {
                $usage['disk_free_bytes'] = (int) $free;
                $usage['disk_total_bytes'] = (int) $total;
            }
        }
        $db = $this->databaseBytes();
        if ($db !== null) {
            $usage['db_bytes'] = $db;
        }
        $this->prune();

        return $usage;
    }

    public static function isBot(string $agent): bool
    {
        return $agent === '' || (bool) preg_match('/bot|crawl|spider|slurp|curl|wget|python|monitor|uptime|lighthouse|headless|preview|facebookexternalhit|whatsapp/i', $agent);
    }

    /** @return array<string, array{day: string, views: int, bandwidth_bytes: int}> */
    private function days(): array
    {
        $out = [];
        foreach ((array) glob($this->trafficDir().'/*.txt') as $file) {
            $day = basename((string) $file, '.txt');
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                continue;
            }
            [$views, $bytes] = self::parse((string) @file_get_contents((string) $file));
            $out[$day] = ['day' => $day, 'views' => $views, 'bandwidth_bytes' => $bytes];
        }
        ksort($out);

        return array_slice($out, -self::KEEP_DAYS, null, true);
    }

    /** Folder sizes, cached for a day so the heartbeat stays quick. */
    private function sizes(): array
    {
        $cache = $this->config['work_dir'].'/usage-sizes.json';
        $cached = is_file($cache) ? json_decode((string) @file_get_contents($cache), true) : null;
        if (is_array($cached) && ($cached['at'] ?? 0) > time() - self::SIZE_TTL) {
            unset($cached['at']);

            return $cached;
        }

        $sizes = [];
        if ($this->config['root'] && is_dir($this->config['root'])) {
            $sizes['files_bytes'] = $this->folderBytes((string) $this->config['root']);
        }
        if ($this->config['uploads'] && is_dir($this->config['uploads'])) {
            $sizes['uploads_bytes'] = $this->folderBytes((string) $this->config['uploads']);
        }
        @file_put_contents($cache, json_encode($sizes + ['at' => time()]), LOCK_EX);

        return $sizes;
    }

    private function folderBytes(string $dir): int
    {
        $total = 0;
        $deadline = microtime(true) + self::WALK_SECONDS;
        $exclude = array_map(function ($p) {
            return rtrim(str_replace('\\', '/', (string) $p), '/');
        }, (array) $this->config['exclude']);
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                    function (\SplFileInfo $f) use ($exclude) {
                        return ! $f->isLink() && ! in_array(str_replace('\\', '/', $f->getPathname()), $exclude, true);
                    }
                ),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($it as $file) {
                if ($file->isFile()) {
                    $total += (int) $file->getSize();
                }
                if (microtime(true) > $deadline) {
                    break; // huge site: report what we counted rather than slow the request
                }
            }
        } catch (\Throwable $e) {
            // unreadable folder: keep the partial total
        }

        return $total;
    }

    private function databaseBytes(): ?int
    {
        $pdo = $this->config['pdo'];
        if (is_callable($pdo)) {
            try {
                $pdo = $pdo();
            } catch (\Throwable $e) {
                return null;
            }
        }
        if (! $pdo instanceof \PDO) {
            return null;
        }
        try {
            $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
            if ($driver === 'mysql') {
                $v = $pdo->query('SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();

                return (int) $v;
            }
            if ($driver === 'sqlite') {
                $pages = (int) $pdo->query('PRAGMA page_count')->fetchColumn();
                $size = (int) $pdo->query('PRAGMA page_size')->fetchColumn();

                return $pages * $size;
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    private function prune(): void
    {
        $oldest = gmdate('Y-m-d', time() - (self::KEEP_DAYS + 5) * 86400);
        foreach ((array) glob($this->trafficDir().'/*.txt') as $file) {
            if (basename((string) $file, '.txt') < $oldest) {
                @unlink((string) $file);
            }
        }
    }

    private function trafficDir(): string
    {
        return rtrim((string) $this->config['work_dir'], '/').'/traffic';
    }

    /** @return array{0: int, 1: int} */
    private static function parse(string $raw): array
    {
        $parts = preg_split('/\s+/', trim($raw));

        return [max(0, (int) ($parts[0] ?? 0)), max(0, (int) ($parts[1] ?? 0))];
    }
}
