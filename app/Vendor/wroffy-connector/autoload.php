<?php
/**
 * Plain-PHP autoloader for projects that don't use Composer:
 *     require __DIR__.'/wroffy-connector/autoload.php';
 */
spl_autoload_register(function ($class) {
    $prefix = 'Wroffy\\Connector\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    if (is_file($file)) {
        require $file;
    }
});
