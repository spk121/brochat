<?php

declare(strict_types=1);

/**
 * Shared start-up for the web front controller and the command-line tool.
 * Returns a ready-to-use BroChat\App.
 */

use BroChat\App;
use BroChat\Config;
use BroChat\Database;

if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require __DIR__ . '/vendor/autoload.php';
} else {
    // No Composer on the server? The app has no runtime dependencies, so a
    // minimal PSR-4 autoloader is enough.
    spl_autoload_register(static function (string $class): void {
        $prefix = 'BroChat\\';
        if (str_starts_with($class, $prefix)) {
            $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
}

$config = Config::load(__DIR__);
date_default_timezone_set('UTC');

foreach ([$config->dataDir, $config->mediaDir] as $dir) {
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException("Cannot create directory {$dir}");
    }
}

return new App($config, Database::openFile($config->databasePath()), __DIR__);
