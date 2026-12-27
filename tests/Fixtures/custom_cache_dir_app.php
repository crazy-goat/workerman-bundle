<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Runtime;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\CustomCacheDirKernel;

$_SERVER['APP_RUNTIME'] = Runtime::class;

$_SERVER['APP_RUNTIME_OPTIONS'] = ['project_dir' => (string) getenv('WMB_CACHE_APP_DIR'), 'disable_dotenv' => true];

require_once dirname(__DIR__, 2) . '/vendor/autoload_runtime.php';

SubprocessCoverage::start();

require_once __DIR__ . '/custom_cache_dir_autoload.php';

return static fn(array $context): CustomCacheDirKernel => new CustomCacheDirKernel(
    $context['APP_ENV'],
    (bool) $context['APP_DEBUG'],
    (string) getenv('WMB_CACHE_APP_DIR'),
);
