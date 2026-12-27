<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Event\WorkerStoppingEvent;
use CrazyGoat\WorkermanBundle\Util\Wait;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Workerman\Worker;

final class WorkerDrainKernel extends Kernel implements EventSubscriberInterface
{
    use MicroKernelTrait;

    public const DOWNLOAD_BYTES = 16 * 1024 * 1024;

    public function __construct(private readonly string $runtimeDir)
    {
        parent::__construct('test', false);
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerStoppingEvent::class => 'onWorkerStopping'];
    }

    public function onWorkerStopping(): void
    {
        $this->record('stopping');
    }

    public function shutdown(): void
    {
        if ($this->booted) {
            $this->record('shutdown');
        }
        parent::shutdown();
    }

    protected function initializeContainer(): void
    {
        parent::initializeContainer();
        $this->record('boot');
    }

    private function record(string $event): void
    {
        \file_put_contents($this->runtimeDir . '/lifecycle', \sprintf("%s %d\n", $event, \getmypid()), \FILE_APPEND);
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

    public function pid(): Response
    {
        $this->record('request');

        return new Response((string) \getmypid());
    }

    public function body(Request $request): Response
    {
        return new Response((string) \strlen($request->getContent()));
    }

    public function overrun(): Response
    {
        \pcntl_alarm(0);
        $until = \microtime(true) + 1.2;
        Wait::until(static fn(): bool => \microtime(true) > $until, 3);

        return new Response((string) \getmypid());
    }

    public function gap(): Response
    {
        $loop = Worker::$globalEvent;
        $loop?->onSignal(\SIGWINCH, static function (): void {
            \posix_kill((int) \getmypid(), \SIGQUIT);
        });
        \posix_kill((int) \getmypid(), \SIGWINCH);

        return new Response((string) \getmypid());
    }

    public function slow(): Response
    {
        $this->waitForRelease();

        return new Response((string) \getmypid());
    }

    public function stream(): StreamedResponse
    {
        return new StreamedResponse(function (): void {
            echo 'first ';
            \ob_flush();
            \flush();
            $this->waitForRelease();
            echo 'last';
        }, Response::HTTP_OK, ['Content-Type' => 'text/event-stream']);
    }

    public function file(): BinaryFileResponse
    {
        $path = $this->runtimeDir . '/download';
        \file_put_contents($path, \str_repeat('x', self::DOWNLOAD_BYTES));

        return new BinaryFileResponse($path, Response::HTTP_OK, ['Content-Type' => 'application/octet-stream']);
    }

    private function waitForRelease(): void
    {
        \touch($this->runtimeDir . '/running');
        Wait::until(function (): bool {
            \clearstatcache();

            return \is_file($this->runtimeDir . '/release');
        }, 20);
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true]);

        $maxRequests = (int) \getenv('WMB_DRAIN_MAX_REQUESTS');
        $tls = \str_starts_with((string) \getenv('WMB_DRAIN_LISTEN'), 'https://')
            ? ['local_cert' => $this->runtimeDir . '/server.pem', 'local_pk' => $this->runtimeDir . '/server.key']
            : [];
        $container->extension('workerman', [
            'pid_file' => $this->runtimeDir . '/workerman.pid',
            'log_file' => $this->runtimeDir . '/workerman.log',
            'stdout_file' => $this->runtimeDir . '/stdout.log',
            'stop_timeout' => (int) (\getenv('WMB_DRAIN_STOP_TIMEOUT') ?: 15),
            'max_package_size' => (int) (\getenv('WMB_DRAIN_MAX_PACKAGE') ?: 10 * 1024 * 1024),
            'graceful_stop_timeout' => 20,
            'keepalive_timeout' => 60,
            'reload_strategy' => [
                'exception' => ['active' => false],
                'max_requests' => ['active' => $maxRequests > 0, 'requests' => \max(1, $maxRequests), 'dispersion' => 0],
            ],
            'servers' => [[
                'name' => 'drain',
                'listen' => '%env(WMB_DRAIN_LISTEN)%',
                'processes' => 1,
                'reuse_port' => (bool) \getenv('WMB_DRAIN_REUSE_PORT'),
                'health_check' => '/health',
                'max_execution_time' => (int) \getenv('WMB_DRAIN_MAX_EXECUTION_TIME'),
                ...$tls,
            ]],
        ]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        foreach (['pid', 'body', 'slow', 'stream', 'file', 'overrun', 'gap'] as $name) {
            $routes->add($name, '/' . $name)->controller('kernel::' . $name);
        }
    }
}
