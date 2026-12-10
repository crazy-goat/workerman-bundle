<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Runner;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\EnvDriftKernel;
use Workerman\Worker;

require __DIR__ . '/../../vendor/autoload.php';

SubprocessCoverage::start();

final readonly class EnvDriftRunner extends Runner
{
    protected function runWorkers(): void
    {
        $workers = Worker::getAllWorkers();
        $worker = end($workers);
        if (!$worker instanceof Worker) {
            throw new \RuntimeException('Runner did not create a worker');
        }

        fwrite(STDOUT, $worker->getSocketName() . PHP_EOL);
    }
}

/** @var list<string> $argv */
$projectDir = $argv[1];
unset($_SERVER['APP_CACHE_DIR'], $_SERVER['WORKERMAN_RUNTIME_DIR']);
Worker::$command = 'start';
$kernelFactory = new KernelFactory(static fn(): EnvDriftKernel => new EnvDriftKernel('test', false, $projectDir), []);
$runner = new EnvDriftRunner($kernelFactory);

foreach (['18080', '18081'] as $port) {
    $_SERVER['WMB_RUNNER_ENV_DRIFT_PORT'] = $port;
    $runner->run();
}
