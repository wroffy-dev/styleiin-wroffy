<?php

namespace Wroffy\Connector\Storage;

/** Where the connector keeps its site id, token and last-known license state. */
interface StorageInterface
{
    public function get(string $key, $default = null);

    public function set(array $values): void;

    public function forget(array $keys): void;
}
