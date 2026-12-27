<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\StartFailureKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

SubprocessCoverage::start();

(new Application(new StartFailureKernel((string) getenv('WMB_START_DIR'), (string) getenv('WMB_START_LISTEN'))))->run();
