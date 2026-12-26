<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Runtime;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\EventLoopKernel;
use Workerman\Events\Event;
use Workerman\Worker;

$_SERVER['APP_RUNTIME'] = Runtime::class;

require_once dirname(__DIR__, 2) . '/vendor/autoload_runtime.php';

SubprocessCoverage::start();

if (getenv('WMB_LOOP_PRESET_EVENT') === '1') {
    Worker::$eventLoopClass = Event::class;
}

return static fn(): EventLoopKernel => new EventLoopKernel((string) getenv('WMB_LOOP_DIR'));
