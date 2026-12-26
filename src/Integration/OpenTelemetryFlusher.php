<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Integration;

use OpenTelemetry\API\Globals;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Psr\Container\ContainerInterface;
use Workerman\Worker;

/**
 * @internal
 */
final readonly class OpenTelemetryFlusher
{
    public function __construct(private int $timeLimit)
    {
    }

    public static function fromContainer(ContainerInterface $container): ?self
    {
        $flusher = $container->has('workerman.opentelemetry') ? $container->get('workerman.opentelemetry') : null;

        return $flusher instanceof self ? $flusher : null;
    }

    public function forceFlush(): void
    {
        $this->send(static fn(TracerProviderInterface $provider): bool => $provider->forceFlush());
    }

    public function shutdown(string $marker = ''): void
    {
        $this->send(static fn(TracerProviderInterface $provider): bool => $provider->shutdown(), $marker);
    }

    public function sendOnStop(Worker $worker): void
    {
        $onStop = $worker->onWorkerStop;
        $worker->onWorkerStop = function (Worker $worker) use ($onStop): void {
            try {
                if ($onStop !== null) {
                    $onStop($worker);
                }
            } finally {
                $this->forceFlush();
            }
        };
    }

    /**
     * @param \Closure(TracerProviderInterface): bool $send
     */
    private function send(\Closure $send, string $marker = ''): void
    {
        try {
            $provider = Globals::tracerProvider();
        } catch (\Throwable $e) {
            $this->log($e);

            return;
        }

        if (!$provider instanceof TracerProviderInterface) {
            return;
        }

        $previousHandler = pcntl_signal_get_handler(\SIGALRM);
        pcntl_signal(\SIGALRM, \SIG_DFL);
        $previousAlarm = pcntl_alarm(max(1, $this->timeLimit));
        if ($marker !== '') {
            @touch($marker);
        }

        try {
            $send($provider);
        } catch (\Throwable $e) {
            $this->log($e);
        } finally {
            if ($marker !== '') {
                @unlink($marker);
            }
            pcntl_alarm($previousAlarm);
            pcntl_signal(\SIGALRM, $previousHandler);
        }
    }

    private function log(\Throwable $e): void
    {
        Worker::log(sprintf('[ERROR] OpenTelemetry: cannot send the last spans: %s in %s:%d', $e::class, $e->getFile(), $e->getLine()));
    }
}
