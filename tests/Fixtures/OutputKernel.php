<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Event\WorkerStartedEvent;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Workerman\Timer;

final class OutputKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $runtimeDir)
    {
        parent::__construct('test', (bool) getenv('WMB_PROBE_DEBUG'));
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

    #[AsEventListener]
    public function onWorkerStarted(WorkerStartedEvent $event): void
    {
        ini_set('display_errors', '1');

        if (getenv('WMB_PROBE_BOOT_OUTPUT')) {
            echo 'from-start-listener';
            Timer::add(0.1, static function (): void {
                echo 'from-timer';
            }, persistent: false);
        }
    }

    #[AsEventListener]
    public function onTerminate(TerminateEvent $event): void
    {
        if ($event->getRequest()->query->has('terminate')) {
            echo 'from-terminate';
        }
    }

    public function session(Request $request): Response
    {
        $session = $request->getSession();
        $count = $session->get('count', 0) + 1;
        $session->set('count', $count);

        return new Response('count ' . $count);
    }

    public function output(Request $request): Response
    {
        $kind = $request->query->getString('kind');
        match ($kind) {
            'echo' => print 'from-controller',
            'lines' => print "first\n2026-01-01 00:00:00 pid:1 second\r\x1b[2J",
            'long' => print str_repeat('A', 1_000_000),
            'bytes' => print "\xff\x00\x9b",
            'warning' => $this->warn(),
            'left-open' => $this->leaveBuffersOpen(),
            'closed-one' => $this->closeOneBufferTooMany(),
            'closed-all' => $this->closeAllBuffers(),
            'closed-all-echo' => $this->echoAfterClosingAllBuffers(),
            'fork' => $this->fork(),
            default => null,
        };

        if ($kind === 'throw') {
            echo 'before-throw';

            throw new \RuntimeException('failed');
        }

        if ($kind === 'exit') {
            register_shutdown_function(static function (): void {
                echo 'from-shutdown';
            });
            echo 'before-exit ';

            exit(0);
        }

        if ($kind === 'busy') {
            echo 'before-limit';
            $end = microtime(true) + 30;
            while (microtime(true) < $end) {
                usleep(1000);
            }
        }

        return new Response('done');
    }

    public function hints(Request $request): Response
    {
        if ($request->query->has('echo')) {
            echo 'before-hint';
        }

        $response = new Response('hinted');
        $response->headers->set('Link', '</style.css>; rel="preload"');
        $response->sendHeaders(103);

        return $response;
    }

    public function stream(): StreamedResponse
    {
        echo 'before-stream';

        return new StreamedResponse(static function (): void {
            echo 'streamed ';
            ob_flush();
            flush();
            echo 'body';
        });
    }

    private function warn(): void
    {
        trigger_error('from-warning', \E_USER_WARNING);
    }

    private function leaveBuffersOpen(): void
    {
        ob_start();
        echo 'outer-left ';
        ob_start();
        echo 'inner-left';
    }

    private function closeOneBufferTooMany(): void
    {
        ob_end_clean();
        echo 'after-one';
    }

    private function closeAllBuffers(): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
    }

    private function echoAfterClosingAllBuffers(): void
    {
        $this->closeAllBuffers();
        echo 'after-close';
    }

    private function fork(): void
    {
        echo 'before-fork';
        $child = pcntl_fork();
        if ($child === 0) {
            exit(0);
        }
        pcntl_waitpid($child, $status);
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test' => true,
            'session' => [
                'storage_factory_id' => 'session.storage.factory.native',
                'save_path' => $this->runtimeDir . '/sessions',
            ],
        ]);

        $container->extension('workerman', [
            'pid_file' => $this->runtimeDir . '/workerman.pid',
            'log_file' => $this->runtimeDir . '/workerman.log',
            'stdout_file' => $this->runtimeDir . '/stdout.log',
            'servers' => [[
                'name' => 'probed',
                'listen' => '%env(WMB_PROBE_LISTEN)%',
                'processes' => 1,
                'early_hints' => true,
                'max_execution_time' => 2,
            ]],
        ]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('session', '/session')->controller('kernel::session');
        $routes->add('output', '/output')->controller('kernel::output');
        $routes->add('hints', '/hints')->controller('kernel::hints');
        $routes->add('stream', '/stream')->controller('kernel::stream');
    }
}
