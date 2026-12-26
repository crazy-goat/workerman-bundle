<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\ConfigLoader;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Runner;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\EnvDriftKernel;
use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use Workerman\Worker;

require __DIR__ . '/../../vendor/autoload.php';

SubprocessCoverage::start();

final readonly class StaticRootsRunner extends Runner
{
    protected function runWorkers(): void
    {
        $roots = (new \ReflectionProperty(MasterWorker::class, 'staticRoots'))->getValue();
        echo json_encode(['roots' => $roots, 'log' => file_get_contents(Worker::$logFile)], JSON_THROW_ON_ERROR);
    }
}

/** @var list<string> $argv */
$projectDir = $argv[1];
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
    'servers' => [['name' => 'a', 'listen' => 'http://127.0.0.1:18090', 'serve_files' => true, 'root_dir' => $projectDir . '/public']],
    'static_roots' => [$projectDir . '/assets'],
    'unchecked_static_roots' => ['app.env_files'],
    'reload_strategy' => ['file_monitor' => ['active' => false]],
]);
$loader->setProcessConfig([]);
$loader->setSchedulerConfig([]);
$loader->setBuildConfig([]);
$loader->warmUp($cacheDir);

Worker::$command = 'start';
(new StaticRootsRunner(new KernelFactory(static fn(): EnvDriftKernel => new EnvDriftKernel('test', false, $projectDir), [])))->run();
