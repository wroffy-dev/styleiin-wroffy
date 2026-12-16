<?php

namespace Wroffy\Connector\Storage;

/**
 * Stores state as JSON in a file. Put it OUTSIDE the public web root
 * (e.g. storage/wroffy-connector.json) because it holds the signing token.
 */
class FileStorage implements StorageInterface
{
    /** @var string */
    private $path;

    /** @var array|null */
    private $data;

    public function __construct(string $path)
    {
        $this->path = $path;
    }

    public function get(string $key, $default = null)
    {
        $data = $this->load();

        return array_key_exists($key, $data) ? $data[$key] : $default;
    }

    public function set(array $values): void
    {
        $this->data = array_merge($this->load(), $values);
        $this->write();
    }

    public function forget(array $keys): void
    {
        $this->data = array_diff_key($this->load(), array_flip($keys));
        $this->write();
    }

    private function load(): array
    {
        if ($this->data === null) {
            $this->data = [];
            if (is_file($this->path)) {
                $decoded = json_decode((string) @file_get_contents($this->path), true);
                $this->data = is_array($decoded) ? $decoded : [];
            }
        }

        return $this->data;
    }

    private function write(): void
    {
        $dir = dirname($this->path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $tmp = $this->path.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($tmp, json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new \RuntimeException("Wroffy connector: cannot write state file {$this->path}");
        }
        @chmod($tmp, 0600);
        rename($tmp, $this->path);
    }
}
