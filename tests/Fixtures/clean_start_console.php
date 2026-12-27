<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\CleanStartKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

$_SERVER['APP_RUNTIME_OPTIONS'] = ['project_dir' => (string) getenv('WMB_CLEAN_APP_DIR'), 'disable_dotenv' => false];

require_once dirname(__DIR__, 2) . '/vendor/autoload_runtime.php';

SubprocessCoverage::start();

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'WmbCleanStart\\')) {
        require getenv('WMB_CLEAN_APP_DIR') . '/src/' . substr($class, strlen('WmbCleanStart\\')) . '.php';
    }
});

return static fn(array $context): Application => new Application(new CleanStartKernel(
    $context['APP_ENV'],
    (bool) $context['APP_DEBUG'],
    (string) getenv('WMB_CLEAN_APP_DIR'),
));
