<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\ZeroDowntimeKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

SubprocessCoverage::start();

(new Application(new ZeroDowntimeKernel((string) getenv('WMB_ZDT_DIR'), (string) getenv('WMB_ZDT_RELEASE'))))->run();
