<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\AsyncProcess\AsyncProcessKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

SubprocessCoverage::start();

$workerman = json_decode((string) getenv('WMB_ASYNC_CONFIG'), true, flags: \JSON_THROW_ON_ERROR);
assert(is_array($workerman));

(new Application(new AsyncProcessKernel((string) getenv('WMB_ASYNC_DIR'), (string) getenv('WMB_ASYNC_SCENARIO'), $workerman)))->run();
