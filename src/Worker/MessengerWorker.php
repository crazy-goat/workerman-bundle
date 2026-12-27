<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Integration\OpenTelemetryFlusher;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Messenger\Consumer;
use CrazyGoat\WorkermanBundle\Messenger\ConsumerConfig;
use CrazyGoat\WorkermanBundle\Util\ProcessTerminator;
use Workerman\Worker;

final readonly class MessengerWorker
{
    private const PROCESS_TITLE = '[Messenger]';

    /**
     * @param mixed[] $restartConfig
     */
    public function __construct(
        KernelFactory $kernelFactory,
        ?string $user,
        ?string $group,
        ConsumerConfig $consumer,
        array $restartConfig = [],
        string $runtimeDir = '',
    ) {
        if ($consumer->processes <= 0) {
            return;
        }

        $delay = $restartConfig['delay'] ?? 0;
        $backoff = RestartBackoff::fromConfig($runtimeDir, $restartConfig, max(1, is_numeric($delay) ? (int) $delay : 0));
        $stateKey = sprintf('messenger:%d:%s', $consumer->index, $consumer->name());

        $worker = new MasterWorker();
        $worker->name = sprintf('%s %s', self::PROCESS_TITLE, $consumer->name());
        $worker->user = $user ?? '';
        $worker->group = $group ?? '';
        $worker->count = $consumer->processes;
        $worker->onWorkerStart = static function (Worker $worker) use ($kernelFactory, $consumer, $backoff, $stateKey): never {
            WorkerAccount::assertApplied($worker);
            $slot = sprintf('%s:%d', $stateKey, $worker->id);
            $backoff->beforeStart($slot, 'Messenger consumer', $consumer->name(), static fn(string $message) => $worker->log($message));

            $runner = new Consumer();
            $runner->handleSignals();
            $worker->log(sprintf('%s started', $worker->name));

            $spans = null;

            try {
                $kernel = $kernelFactory->bootKernel();
                $spans = OpenTelemetryFlusher::fromContainer($kernel->getContainer());
                $healthy = $runner->consume($kernel, $consumer);
                if (!$healthy) {
                    $worker->log(sprintf('%s ended at once without a message. Check "memory_limit" and the output of the consumer.', $worker->name));
                }
            } catch (\Throwable $e) {
                $healthy = false;
                $worker->log(sprintf('%s failed: [%s] %s in %s:%d', $worker->name, $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
            }

            $healthy = $healthy || $runner->isStopRequested();
            if ($healthy) {
                $backoff->forget($slot);
            }

            $spans?->shutdown();

            if (!$healthy) {
                sleep(1);
            }
            ProcessTerminator::terminate($healthy ? 0 : 1);
        };
    }
}
