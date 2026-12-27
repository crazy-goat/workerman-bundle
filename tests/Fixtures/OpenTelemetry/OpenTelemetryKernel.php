<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\OpenTelemetry;

use CrazyGoat\WorkermanBundle\Event\WorkerStoppingEvent;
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

        if (!$booted) {
            Spans::make('boot');
        }
    }

    public function shutdown(): void
    {
        if ($this->booted) {
            Spans::record('shutdown');
        }

        parent::shutdown();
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
            'runtime_dir' => $this->dir,
            'stop_timeout' => 3,
            'servers' => [['name' => 'main', 'listen' => 'http+unix://' . $this->dir . '/app.sock', 'processes' => 1]],
            'messenger' => [['transports' => ['async']]],
        ]);

        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->set('sentry.client', \stdClass::class);
        $services->set(Spans::class)
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'onRequest'])
            ->tag('kernel.event_listener', ['event' => WorkerStartedEvent::class, 'method' => 'onConsumerStarted'])
            ->tag('kernel.event_listener', ['event' => WorkerStoppingEvent::class, 'method' => 'onWorkerStopping'])
            ->tag('workerman.task', ['name' => 'task', 'schedule' => '1 second', 'method' => 'task'])
            ->tag('workerman.process', ['name' => 'process', 'processes' => 1, 'method' => 'process']);
        $services->set('spans.failing', Spans::class)
            ->tag('workerman.task', ['name' => 'failing', 'schedule' => '1 second', 'method' => 'failing']);
        $services->set('spans.async', Spans::class)
            ->tag('workerman.process', ['name' => 'async', 'processes' => 1, 'method' => 'async', 'async' => true]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('pid', '/pid')->controller('kernel::pid');
    }
}
