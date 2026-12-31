<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\OpenTelemetry;

use OpenTelemetry\API\Globals;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Workerman\Timer;

final class Spans
{
    public static function make(string $name): void
    {
        Globals::tracerProvider()->getTracer('test')->spanBuilder($name . ' ' . getmypid())->startSpan()->end();
        \Sentry\logger()->info($name);
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            self::make('request');
        }
    }

    public function onConsumerStarted(): void
    {
        self::make('consumer');
    }

    public function task(): void
    {
        ob_start(static function (string $output): string {
            file_put_contents(getenv('WMB_OTEL_DIR') . '/output', $output, FILE_APPEND);

            return '';
        });
        echo "task output\n";
        self::make('task');
    }

    public function failing(): never
    {
        self::make('failing');

        throw new \RuntimeException('the task fails');
    }

    public function onWorkerStopping(): void
    {
        self::record('listener');
    }

    public static function record(string $what): void
    {
        file_put_contents(getenv('WMB_OTEL_DIR') . '/events', sprintf("%s %d\n", $what, getmypid()), FILE_APPEND);
    }

    public function async(): void
    {
        Timer::add(60, static function (): void {
        });
        self::make('async');
    }

    public function process(): void
    {
        self::make('process');
    }
}
