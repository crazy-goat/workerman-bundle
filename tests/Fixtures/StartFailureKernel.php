<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

final class StartFailureKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $runtimeDir, private readonly string $listen)
    {
        parent::__construct('test', (bool) getenv('WMB_START_DEBUG'));
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new WorkermanBundle()];
    }

    public function getCacheDir(): string
    {
        return $_SERVER['APP_CACHE_DIR'] . '/' . $this->environment;
    }

    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    public function getLogDir(): string
    {
        return $this->runtimeDir . '/log';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true]);
        $container->services()->set(StartFailureMiddleware::class)->args([$this->runtimeDir]);
        $container->extension('workerman', [
            'pid_file' => $this->runtimeDir . '/workerman.pid',
            'log_file' => $this->runtimeDir . '/workerman.log',
            'stdout_file' => $this->runtimeDir . '/stdout.log',
            'servers' => [
                [
                    'name' => 'main',
                    'listen' => $this->listen,
                    'processes' => 1,
                    'middlewares' => [StartFailureMiddleware::class],
                    'local_cert' => getenv('WMB_START_CERT') ?: null,
                    'local_pk' => getenv('WMB_START_KEY') ?: null,
                ],
            ],
        ]);
    }
}
