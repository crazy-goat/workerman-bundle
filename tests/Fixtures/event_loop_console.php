<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\EventLoopKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Workerman\Events\Event;
use Workerman\Worker;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

SubprocessCoverage::start();

if (getenv('WMB_LOOP_PRESET_EVENT') === '1') {
    Worker::$eventLoopClass = Event::class;
}

(new Application(new EventLoopKernel((string) getenv('WMB_LOOP_DIR'))))->run();
