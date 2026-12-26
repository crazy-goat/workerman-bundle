<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\ConfigLoader;
use CrazyGoat\WorkermanBundle\ProcessInspector;
use CrazyGoat\WorkermanBundle\RunOverrides;
use CrazyGoat\WorkermanBundle\ServerManager;
use CrazyGoat\WorkermanBundle\StatusFileReader;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\RunOverridesKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

SubprocessCoverage::start();

$kernel = new RunOverridesKernel((string) getenv('WMB_OVERRIDES_RUNTIME_DIR'));

if (($_SERVER['argv'][1] ?? '') !== 'restart-through-server-manager') {
    (new Application($kernel))->run();

    return;
}

$kernel->boot();
$configLoader = $kernel->getContainer()->get('workerman.config_loader');
assert($configLoader instanceof ConfigLoader);
$serverManager = new ServerManager($kernel, $configLoader, new ProcessInspector(), new StatusFileReader($configLoader));

try {
    $serverManager->restart(true, false, new RunOverrides(processes: '0'));
} catch (InvalidConfigurationException $e) {
    echo 'refused: ' . $e->getMessage();
}
