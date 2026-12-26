<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\OpenTelemetry;

use OpenTelemetry\API\Globals;
use Symfony\Component\HttpKernel\Event\RequestEvent;

final class Spans
{
    public static function make(string $name): void
    {
        Globals::tracerProvider()->getTracer('test')->spanBuilder($name . ' ' . getmypid())->startSpan()->end();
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
        self::make('task');
    }

    public function process(): void
    {
        self::make('process');
    }
}
