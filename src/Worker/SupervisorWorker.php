<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Integration\TelemetryFlusher;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Supervisor\EventLoopProcess;
use CrazyGoat\WorkermanBundle\Supervisor\ProcessHandler;
use CrazyGoat\WorkermanBundle\Util\ProcessTerminator;
use CrazyGoat\WorkermanBundle\Util\ServiceMethod;
use Workerman\Worker;

final readonly class SupervisorWorker
{
    private const PROCESS_TITLE = '[Process]';

    /**
     * @param mixed[] $processConfig
     * @param mixed[] $restartConfig
     */
    public function __construct(
        KernelFactory $kernelFactory,
        ?string $user,
        ?string $group,
        array $processConfig,
        array $restartConfig = [],
        string $runtimeDir = '',
    ) {
        foreach ($processConfig as $serviceId => $serviceConfig) {
            if (!is_array($serviceConfig)) {
                continue;
            }

            if (isset($serviceConfig['processes']) && $serviceConfig['processes'] <= 0) {
                continue;
            }

            $this->registerProcess($kernelFactory, $user, $group, $serviceId, $serviceConfig, $restartConfig, $runtimeDir);
        }
    }

    /**
     * @param array-key $serviceId
     * @param mixed[] $serviceConfig
     * @param mixed[] $restartConfig
     */
    private function registerProcess(
        KernelFactory $kernelFactory,
        ?string $user,
        ?string $group,
        $serviceId,
        array $serviceConfig,
        array $restartConfig,
        string $runtimeDir,
    ): void {
        $taskName = empty($serviceConfig['name']) ? $serviceId : $serviceConfig['name'];
        assert(is_string($taskName));
        $processes = $serviceConfig['processes'] ?? 1;
        assert(is_int($processes));
        $method = empty($serviceConfig['method']) ? '__invoke' : $serviceConfig['method'];
        assert(is_string($method));
        $async = $serviceConfig['async'] ?? false;
        if (!is_bool($async)) {
            throw new \InvalidArgumentException(sprintf('Process "%s" has an "async" value that is not a boolean.', $taskName));
        }
        [$restartDelay, $maxRestartDelay] = $this->restartDelays($serviceConfig, $taskName);
        $backoff = RestartBackoff::fromConfig($runtimeDir, $restartConfig, $restartDelay, $maxRestartDelay);
        $stateKey = sprintf('process:%s::%s', $serviceId, $method);
        $worker = new MasterWorker();
        $worker->name = self::PROCESS_TITLE;
        $worker->user = $user ?? '';
        $worker->group = $group ?? '';
        $worker->count = $processes;
        $worker->onWorkerReload = static function (Worker $worker) use ($backoff, $stateKey): void {
            $backoff->forget(sprintf('%s:%d', $stateKey, $worker->id));
        };
        $worker->onWorkerStart = function (Worker $worker) use ($kernelFactory, $serviceId, $taskName, $method, $stateKey, $backoff, $async): void {
            WorkerAccount::assertApplied($worker);
            [$handler, $telemetry] = $backoff->guardStart(
                $worker,
                sprintf('%s:%d', $stateKey, $worker->id),
                'Process',
                $taskName,
                static function () use ($worker, $kernelFactory, $taskName): array {
                    $worker->log(sprintf('%s "%s" started', $worker->name, $taskName));
                    $kernel = $kernelFactory->bootKernel();
                    $telemetry = TelemetryFlusher::fromContainer($kernel->getContainer());
                    $handler = $kernel->getContainer()->get('workerman.process_handler');
                    assert($handler instanceof ProcessHandler);

                    return [$handler, $telemetry];
                },
            );
            $serviceMethod = new ServiceMethod($serviceId, $method);
            $returned = $handler($serviceMethod, $taskName, $async ? $worker : null);
            if ($async && $returned) {
                $telemetry?->sendOnStop($worker);
                EventLoopProcess::attach(
                    $worker,
                    static fn(\Throwable $error) => $handler->reportError($serviceMethod, $taskName, $error),
                );

                return;
            }
            $telemetry?->shutdown();
            $worker->log("Process \"$taskName\" (service: $serviceId::$method) finished unexpectedly");
            ProcessTerminator::terminate(1);
        };
    }

    /**
     * @param mixed[] $serviceConfig
     * @return array{?int, ?int}
     */
    private function restartDelays(array $serviceConfig, string $taskName): array
    {
        $restartDelay = isset($serviceConfig['restart_delay']) ? (int) $serviceConfig['restart_delay'] : null;
        $maxRestartDelay = isset($serviceConfig['max_restart_delay']) ? (int) $serviceConfig['max_restart_delay'] : null;
        if ($restartDelay !== null && $restartDelay < 0) {
            throw new \InvalidArgumentException(sprintf('Process "%s" has a negative restart_delay.', $taskName));
        }
        if ($maxRestartDelay !== null && $maxRestartDelay < 0) {
            throw new \InvalidArgumentException(sprintf('Process "%s" has a negative max_restart_delay.', $taskName));
        }

        return [$restartDelay, $maxRestartDelay];
    }
}
