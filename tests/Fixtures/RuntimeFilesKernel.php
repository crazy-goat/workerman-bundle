<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class RuntimeFilesKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $filesDir)
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new WorkermanBundle()];
    }

    public function getCacheDir(): string
    {
        return getenv('APP_CACHE_DIR') . '/' . $this->environment;
    }

    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    public function getLogDir(): string
    {
        return getenv('APP_CACHE_DIR') . '/log';
    }

    public function worker(): Response
    {
        return new Response((string) getmypid());
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true]);
        $container->extension('workerman', [
            'user' => getenv('WMB_FILES_USER') ?: null,
            'pid_file' => $this->filesDir . '/' . (getenv('WMB_FILES_PID') ?: 'workerman.pid'),
            'log_file' => (getenv('WMB_FILES_LOGS') ?: $this->filesDir) . '/workerman.log',
            'log_file_max_size' => getenv('WMB_FILES_LOG_MAX') === false ? null : (int) getenv('WMB_FILES_LOG_MAX'),
            'stdout_file' => $this->filesDir . '/stdout.log',
            'servers' => [['name' => 'files', 'listen' => getenv('WMB_FILES_LISTEN') ?: 'http://127.0.0.1:' . getenv('WMB_FILES_PORT'), 'processes' => 1, 'reuse_port' => getenv('WMB_FILES_EXTRA') === 'reuse_port']],
        ]);
        $container->services()->set('logger', NullLogger::class);
        if (getenv('WMB_FILES_EXTRA') === 'busy') {
            $container->services()->set(RuntimeFilesBusyProcess::class)->args([$this->filesDir])
                ->tag('workerman.process');
        }
        if (getenv('WMB_FILES_EXTRA') === 'task') {
            $container->services()->set(RuntimeFilesTask::class)->args([$this->filesDir])
                ->tag('workerman.task', ['schedule' => '1 second']);
        }
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('worker', '/worker')->controller('kernel::worker');
    }
}
