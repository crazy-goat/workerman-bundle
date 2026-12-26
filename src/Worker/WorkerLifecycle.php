<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Event\WorkerStartedEvent;
use CrazyGoat\WorkermanBundle\Event\WorkerStoppingEvent;
use CrazyGoat\WorkermanBundle\Integration\OpenTelemetryFlusher;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Workerman\Worker;

/**
 * @internal
 */
final class WorkerLifecycle
{
    private function __construct()
    {
    }

    public static function start(Worker $worker, KernelInterface $kernel, string $serverName): void
    {
        self::dispatch($kernel, new WorkerStartedEvent($serverName, $worker->id), $serverName);

        $spans = OpenTelemetryFlusher::fromContainer($kernel->getContainer());

        $worker->onWorkerStop = static function (Worker $worker) use ($kernel, $serverName, $spans): void {
            self::dispatch($kernel, new WorkerStoppingEvent($serverName, $worker->id), $serverName);

            try {
                $kernel->shutdown();
            } catch (\Throwable $e) {
                self::log($serverName, 'the kernel shutdown failed', $e);
            }

            $spans?->forceFlush();
        };
    }

    private static function dispatch(KernelInterface $kernel, WorkerStartedEvent|WorkerStoppingEvent $event, string $serverName): void
    {
        try {
            $container = $kernel->getContainer();
            if (!$container->has('event_dispatcher')) {
                return;
            }

            $dispatcher = $container->get('event_dispatcher');
            if ($dispatcher instanceof EventDispatcherInterface) {
                $dispatcher->dispatch($event);
            }
        } catch (\Throwable $e) {
            self::log($serverName, sprintf('a listener of %s failed', $event::class), $e);
        }
    }

    private static function log(string $serverName, string $what, \Throwable $e): void
    {
        MasterWorker::log(sprintf(
            '[ERROR] Server "%s": %s: %s: %s in %s:%d',
            $serverName,
            $what,
            $e::class,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine(),
        ));
    }
}
