<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\ConfigLoader;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Runner;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\EnvDriftKernel;
use Workerman\Worker;

require __DIR__ . '/../../vendor/autoload.php';

SubprocessCoverage::start();

final readonly class ApcuWarningRunner extends Runner
{
    public function __construct(KernelFactory $kernelFactory, private ?bool $disabled)
    {
        parent::__construct($kernelFactory);
    }

    protected function apcuDisabled(): bool
    {
        return $this->disabled ?? parent::apcuDisabled();
    }

    protected function runWorkers(): void
    {
        echo substr_count((string) @file_get_contents(Worker::$logFile), 'APCu is loaded but off for CLI');
    }
}

/** @var list<string> $argv */
[, $projectDir, $command, $disabled, $pool] = $argv;
unset($_SERVER['APP_CACHE_DIR'], $_SERVER['WORKERMAN_RUNTIME_DIR']);

$cacheDir = $projectDir . '/var/cache/test';
$loader = new ConfigLoader($projectDir, $cacheDir, false);
$loader->setWorkermanConfig([
    'pid_file' => $projectDir . '/var/run/workerman.pid',
    'log_file' => $projectDir . '/var/log/workerman.log',
    'stdout_file' => $projectDir . '/var/log/workerman.stdout.log',
    'stop_timeout' => 2,
    'max_package_size' => 1024,
    'user' => null,
    'group' => null,
    'servers' => [],
    'reload_strategy' => ['file_monitor' => ['active' => false]],
]);
if ($pool === 'pool') {
    $loader->setApcuPoolUsed();
}
$loader->setProcessConfig([]);
$loader->setSchedulerConfig([]);
$loader->setBuildConfig([]);
$loader->warmUp($cacheDir);

Worker::$command = $command;
$forced = $disabled === 'real' ? null : $disabled === 'disabled';

(new ApcuWarningRunner(new KernelFactory(static fn(): EnvDriftKernel => new EnvDriftKernel('test', false, $projectDir), []), $forced))->run();
