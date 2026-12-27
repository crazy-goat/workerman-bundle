<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\ConfigLoader;
use CrazyGoat\WorkermanBundle\Exception\InvalidEventLoopException;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Runner;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\EnvDriftKernel;
use Workerman\Events\Event;
use Workerman\Worker;

require __DIR__ . '/../../vendor/autoload.php';

SubprocessCoverage::start();

final readonly class EventLoopRunner extends Runner
{
    protected function runWorkers(): void
    {
        echo Worker::$eventLoopClass;
    }
}

/** @var list<string> $argv */
[, $projectDir, $command, $options] = $argv;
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
    ...json_decode($options, true, flags: JSON_THROW_ON_ERROR),
]);
$loader->setProcessConfig([]);
$loader->setSchedulerConfig([]);
$loader->setBuildConfig([]);
$loader->warmUp($cacheDir);

Worker::$command = $command;
Worker::$eventLoopClass = Event::class;

try {
    (new EventLoopRunner(new KernelFactory(static fn(): EnvDriftKernel => new EnvDriftKernel('test', false, $projectDir), [])))->run();
} catch (InvalidEventLoopException $e) {
    echo $e->getMessage();
}
