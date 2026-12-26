<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\OpenTelemetry;

use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class OpenTelemetryKernel extends Kernel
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

    public function boot(): void
    {
        $booted = $this->booted;
        parent::boot();

        if (!$booted && !is_file($this->dir . '/slow')) {
            Spans::make('boot');
        }
    }

    public function pid(): Response
    {
        return new Response((string) getmypid());
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true, 'messenger' => ['transports' => ['async' => 'in-memory://']]]);
        $container->extension('workerman', [
            'pid_file' => $this->dir . '/workerman.pid',
            'log_file' => $this->dir . '/workerman.log',
            'stdout_file' => $this->dir . '/stdout.log',
            'stop_timeout' => 3,
            'servers' => [['name' => 'main', 'listen' => 'http+unix://' . $this->dir . '/app.sock', 'processes' => 1]],
            'messenger' => [['transports' => ['async']]],
        ]);

        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->set(Spans::class)
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'onRequest'])
            ->tag('kernel.event_listener', ['event' => WorkerStartedEvent::class, 'method' => 'onConsumerStarted'])
            ->tag('workerman.task', ['name' => 'task', 'schedule' => '1 second', 'method' => 'task'])
            ->tag('workerman.process', ['name' => 'process', 'processes' => 1, 'method' => 'process']);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('pid', '/pid')->controller('kernel::pid');
    }
}
