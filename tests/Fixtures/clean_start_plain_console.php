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

$environment = getenv('WMB_CLEAN_ENV');

(new Application(new CleanStartKernel(
    $environment === false ? 'dev' : $environment,
    $environment === false,
    (string) getenv('WMB_CLEAN_APP_DIR'),
)))->run();
