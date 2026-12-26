<?php

declare(strict_types=1);

$loader = require require __DIR__ . '/repository.php';

if (is_file(__DIR__ . '/../without_dotenv')) {
    $loader->unregister();
    spl_autoload_register(static function (string $class) use ($loader): void {
        if (!str_starts_with($class, 'Symfony\\Component\\Dotenv\\')) {
            $loader->loadClass($class);
        }
    });
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'CrazyGoat\\WorkermanBundle\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/../bundle/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
}, true, true);

require __DIR__ . '/../src/Kernel.php';
require __DIR__ . '/../src/ProbeCommand.php';
