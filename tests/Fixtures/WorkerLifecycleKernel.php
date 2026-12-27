<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Event\WorkerStartedEvent;
use CrazyGoat\WorkermanBundle\Event\WorkerStoppingEvent;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class WorkerLifecycleKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $dir)
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new WorkermanBundle()];
    }

    public function getCacheDir(): string
    {
        return $this->dir . '/cache/' . $this->environment;
    }

    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    public function getLogDir(): string
    {
        return $this->dir . '/log';
    }

    public function shutdown(): void
    {
        if ($this->booted && is_file($this->dir . '/events')) {
            file_put_contents($this->dir . '/events', sprintf("shutdown %d\n", getmypid()), FILE_APPEND);
        }

        parent::shutdown();
    }

    public function pid(): Response
    {
        file_put_contents($this->dir . '/events', sprintf("request %d\n", getmypid()), FILE_APPEND);

        return new Response((string) getmypid());
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true]);
        $container->extension('workerman', [
            'pid_file' => $this->dir . '/workerman.pid',
            'log_file' => $this->dir . '/workerman.log',
            'stdout_file' => $this->dir . '/stdout.log',
            'servers' => [
                ['name' => 'lifecycle', 'listen' => 'http+unix://' . $this->dir . '/app.sock', 'processes' => 1],
            ],
            'warm' => ['warm.broken', 'warm.marker'],
            'reload_strategy' => ['max_requests' => ['active' => true, 'requests' => 4, 'dispersion' => 0]],
        ]);
        $container->services()
            ->set('warm.broken', WarmBrokenService::class)
            ->set('warm.marker', WarmMarkerService::class)->private()->args([$this->dir])
            ->set(WorkerLifecycleRecorder::class)
            ->args([$this->dir])
            ->tag('kernel.event_listener', ['event' => WorkerStartedEvent::class, 'method' => 'onStarted'])
            ->tag('kernel.event_listener', ['event' => WorkerStoppingEvent::class, 'method' => 'onStopping']);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('pid', '/pid')->controller('kernel::pid');
    }
}
