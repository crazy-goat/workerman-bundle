<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\ProbeKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require_once dirname(__DIR__, 2) . '/vendor/autoload_runtime.php';

SubprocessCoverage::start();

return static fn(): Application => new Application(new ProbeKernel((string) getenv('WMB_PROBE_DIR')));
