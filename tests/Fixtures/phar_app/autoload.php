<?php

declare(strict_types=1);

require require __DIR__ . '/repository.php';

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
