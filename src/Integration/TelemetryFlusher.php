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
final readonly class TelemetryFlusher
{
    public function __construct(
        private int $timeLimit,
        private ?SentryRequestScope $sentry = null,
        private bool $openTelemetry = true,
    ) {
    }

    public static function fromContainer(ContainerInterface $container): ?self
    {
        $flusher = $container->has('workerman.telemetry') ? $container->get('workerman.telemetry') : null;

        return $flusher instanceof self ? $flusher : null;
    }

    public function discardInherited(): void
    {
        try {
            $this->sentry?->discardBuffered();
        } catch (\Throwable $e) {
            $this->log('Sentry: cannot drop the records of the parent process', $e);
        }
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
        $provider = $this->openTelemetry ? $this->tracerProvider() : null;
        if (!$this->sentry instanceof SentryRequestScope && !$provider instanceof TracerProviderInterface) {
            return;
        }

        $previousHandler = pcntl_signal_get_handler(\SIGALRM);
        pcntl_signal(\SIGALRM, \SIG_DFL);
        $previousAlarm = pcntl_alarm(max(1, $this->timeLimit));
        if ($marker !== '') {
            @touch($marker);
        }

        try {
            try {
                $this->sentry?->flush();
            } catch (\Throwable $e) {
                $this->log('Sentry: cannot send the last logs and metrics', $e);
            }

            try {
                if ($provider instanceof TracerProviderInterface) {
                    $send($provider);
                }
            } catch (\Throwable $e) {
                $this->log('OpenTelemetry: cannot send the last spans', $e);
            }
        } finally {
            if ($marker !== '') {
                @unlink($marker);
            }
            pcntl_alarm($previousAlarm);
            pcntl_signal(\SIGALRM, $previousHandler);
        }
    }

    private function tracerProvider(): ?TracerProviderInterface
    {
        try {
            $provider = Globals::tracerProvider();
        } catch (\Throwable $e) {
            $this->log('OpenTelemetry: cannot send the last spans', $e);

            return null;
        }

        return $provider instanceof TracerProviderInterface ? $provider : null;
    }

    private function log(string $what, \Throwable $e): void
    {
        Worker::log(sprintf('[ERROR] %s: %s in %s:%d', $what, $e::class, $e->getFile(), $e->getLine()));
    }
}
