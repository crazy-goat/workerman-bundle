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
use Workerman\Worker;

final class EventLoopKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $runtimeDir)
    {
        parent::__construct('test', true);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new WorkermanBundle()];
    }

    public function getCacheDir(): string
    {
        return $this->runtimeDir . '/cache/' . $this->environment;
    }

    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    public function getLogDir(): string
    {
        return $this->runtimeDir . '/log';
    }

    public function loop(): Response
    {
        return new Response(!Worker::$globalEvent instanceof \Workerman\Events\EventInterface ? 'none' : Worker::$globalEvent::class);
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true]);
        $container->extension('workerman', [
            'event_loop' => '%env(WMB_LOOP)%',
            'pid_file' => $this->runtimeDir . '/workerman.pid',
            'log_file' => $this->runtimeDir . '/workerman.log',
            'stdout_file' => $this->runtimeDir . '/stdout.log',
            'servers' => [['name' => 'main', 'listen' => 'http://127.0.0.1:%env(WMB_LOOP_PORT)%', 'processes' => 1]],
            'reload_strategy' => ['file_monitor' => ['active' => true, 'source_dir' => [$this->runtimeDir . '/watched']]],
        ]);
        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->set(EventLoopTask::class)->autoconfigure()->args([$this->runtimeDir]);
        $services->set(EventLoopProcess::class)->autoconfigure()->args([$this->runtimeDir]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('loop', '/loop')->controller('kernel::loop');
    }
}
