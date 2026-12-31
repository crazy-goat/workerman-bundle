<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Runner;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\CustomCacheDirKernel;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

SubprocessCoverage::start();

require_once __DIR__ . '/custom_cache_dir_autoload.php';

$dir = (string) getenv('WMB_CACHE_APP_DIR');

$debug = getenv('APP_DEBUG') === '1';
$factory = new KernelFactory(static fn(): CustomCacheDirKernel => new CustomCacheDirKernel($debug ? 'dev' : 'prod', $debug, $dir), []);
$loader = (new Runner($factory))->loadConfig();
$config = $loader->getWorkermanConfig();

echo json_encode([
    'yaml' => $config['status_timeout'],
    'php' => $config['graceful_stop_timeout'],
    'imported' => $config['stop_timeout'],
    'tasks' => array_column($loader->getSchedulerConfig(), 'schedule', 'name'),
], JSON_THROW_ON_ERROR);
