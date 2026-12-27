<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\CleanStartKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

SubprocessCoverage::start();

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'WmbCleanStart\\')) {
        require getenv('WMB_CLEAN_APP_DIR') . '/src/' . substr($class, strlen('WmbCleanStart\\')) . '.php';
    }
});

(new Application(new CleanStartKernel('dev', true, (string) getenv('WMB_CLEAN_APP_DIR'))))->run();
