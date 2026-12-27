<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Runtime;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\ProbeKernel;
use Symfony\Component\HttpKernel\KernelInterface;

$_SERVER['APP_RUNTIME'] = Runtime::class;

require_once dirname(__DIR__, 2) . '/vendor/autoload_runtime.php';

SubprocessCoverage::start();

return static function (): KernelInterface {
    $class = getenv('WMB_PROBE_KERNEL') ?: ProbeKernel::class;

    $kernel = new $class((string) getenv('WMB_PROBE_DIR'));
    assert($kernel instanceof KernelInterface);

    return $kernel;
};
