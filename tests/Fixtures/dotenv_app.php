<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Runtime;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\DotenvKernel;

$_SERVER['APP_RUNTIME'] = Runtime::class;

$_SERVER['APP_RUNTIME_OPTIONS'] = ['project_dir' => (string) getenv('WMB_DOTENV_APP_DIR'), 'disable_dotenv' => false];

require_once dirname(__DIR__, 2) . '/vendor/autoload_runtime.php';

SubprocessCoverage::start();

return static fn(array $context): DotenvKernel => new DotenvKernel(
    $context['APP_ENV'],
    (bool) $context['APP_DEBUG'],
    (string) getenv('WMB_DOTENV_APP_DIR'),
);
