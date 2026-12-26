<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Runtime;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\UnixSocketKernel;

$_SERVER['APP_RUNTIME'] = Runtime::class;

require_once dirname(__DIR__, 2) . '/vendor/autoload_runtime.php';

SubprocessCoverage::start();

return static fn(): UnixSocketKernel => new UnixSocketKernel(
    (string) getenv('WMB_UNIX_RUNTIME_DIR'),
    (string) getenv('WMB_UNIX_SOCKET'),
    (string) getenv('WMB_UNIX_TRUSTED_PROXIES'),
);
