<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Exception\CacheWarmupException;
use CrazyGoat\WorkermanBundle\Exception\WorkermanExceptionInterface;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Runner;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\EnvDriftKernel;
use Workerman\Worker;

require __DIR__ . '/../../vendor/autoload.php';

SubprocessCoverage::start();

final readonly class EnvDriftRunner extends Runner
{
    public function __construct(KernelFactory $kernelFactory, private bool $failFork = false)
    {
        parent::__construct($kernelFactory);
    }

    protected function fork(): int
    {
        return $this->failFork ? -1 : parent::fork();
    }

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
if (($argv[2] ?? null) === 'foreign-app-cache-dir') {
    $_SERVER['APP_CACHE_DIR'] = $projectDir . '/var/other-cache';
}
$kernelFactory = new KernelFactory(static fn(): EnvDriftKernel => new EnvDriftKernel('test', false, $projectDir), []);
$runner = new EnvDriftRunner($kernelFactory);

$_SERVER['WMB_RUNNER_ENV_DRIFT_PORT'] = '18080';
$runner->run();

$_SERVER['WMB_RUNNER_ENV_DRIFT_PORT'] = '18081';
if (($argv[2] ?? null) !== 'fail-rewarm') {
    $runner->run();
    exit(0);
}

try {
    (new EnvDriftRunner($kernelFactory, failFork: true))->run();
} catch (\Throwable $e) {
    if (!$e instanceof WorkermanExceptionInterface || !$e instanceof \RuntimeException || !$e instanceof CacheWarmupException
        || !str_contains($e->getMessage(), 're-warming the cache failed')
    ) {
        throw $e;
    }

    $previous = $e->getPrevious();
    if (!$previous instanceof CacheWarmupException || $previous->getMessage() !== 'Failed to fork process for cache warmup') {
        throw $e;
    }

    exit(0);
}

throw new \RuntimeException('Expected the env-drift re-warm to fail');
