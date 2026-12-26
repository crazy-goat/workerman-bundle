<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Runtime;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\ProfilerKernel;

$_SERVER['APP_RUNTIME'] = Runtime::class;

require_once dirname(__DIR__, 2) . '/vendor/autoload_runtime.php';

SubprocessCoverage::start();

return static fn(array $context): ProfilerKernel => new ProfilerKernel(
    $context['APP_ENV'],
    (bool) $context['APP_DEBUG'],
    (string) getenv('WMB_PROFILER_WORK_DIR'),
    (string) getenv('WMB_PROFILER_LISTEN'),
);
