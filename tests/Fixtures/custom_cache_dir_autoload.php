<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'WmbCacheApp\\')) {
        require getenv('WMB_CACHE_APP_DIR') . '/src/' . substr($class, strlen('WmbCacheApp\\')) . '.php';
    }
});
