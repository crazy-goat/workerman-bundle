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

final readonly class LogSizeRunner extends Runner
{
    protected function runWorkers(): void
    {
        echo Worker::$logFileMaxSize, ' ';
        Worker::$daemonize = true;
        Worker::log('written after the start');
        \clearstatcache();
        echo str_contains((string) file_get_contents(Worker::$logFile), 'the oldest line') ? 'kept' : 'cut';
    }
}

/** @var list<string> $argv */
[, $projectDir, $command, $options, $preset] = $argv;
unset($_SERVER['APP_CACHE_DIR'], $_SERVER['WORKERMAN_RUNTIME_DIR']);

$logFile = $projectDir . '/var/log/workerman.log';
mkdir(dirname($logFile), 0700, true);
file_put_contents($logFile, "the oldest line\n" . str_repeat(str_repeat('x', 1023) . "\n", 11 * 1024));

$cacheDir = $projectDir . '/var/cache/test';
$loader = new ConfigLoader($projectDir, $cacheDir, false);
$loader->setWorkermanConfig([
    'pid_file' => $projectDir . '/var/run/workerman.pid',
    'log_file' => $logFile,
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
if ($preset !== '') {
    Worker::$logFileMaxSize = (int) $preset;
}

try {
    (new LogSizeRunner(new KernelFactory(static fn(): EnvDriftKernel => new EnvDriftKernel('test', false, $projectDir), [])))->run();
} catch (\InvalidArgumentException $e) {
    echo $e->getMessage();
}
