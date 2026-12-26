<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Integration;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\ContextKeys;
use OpenTelemetry\Context\Context;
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

    public function flush(): void
    {
        $previousHandler = pcntl_signal_get_handler(\SIGALRM);
        pcntl_signal(\SIGALRM, \SIG_DFL);
        $previousAlarm = pcntl_alarm(max(1, $this->timeLimit));

        try {
            $this->send();
        } finally {
            pcntl_alarm($previousAlarm);
            pcntl_signal(\SIGALRM, $previousHandler);
        }
    }

    public function flushBeforeFork(): void
    {
        $inContext = Context::getCurrent()->get(ContextKeys::tracerProvider()) !== null;
        if ($inContext || (new \ReflectionProperty(Globals::class, 'globals'))->getValue() !== null) {
            $this->send();
        }
    }

    private function send(): void
    {
        try {
            $provider = Globals::tracerProvider();
            if ($provider instanceof TracerProviderInterface) {
                $provider->forceFlush();
            }
        } catch (\Throwable $e) {
            Worker::log(sprintf('[ERROR] OpenTelemetry: cannot send the last spans: %s in %s:%d', $e::class, $e->getFile(), $e->getLine()));
        }
    }
}
