<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\OpenTelemetry;

use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

final readonly class FileSpanExporter implements SpanExporterInterface
{
    public function __construct(private string $dir)
    {
    }

    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $end = is_file($this->dir . '/slow') ? time() + 60 : 0;
        if ($end !== 0) {
            Spans::record('export');
        }

        while (time() < $end) {
            sleep(1);
        }

        foreach ($batch as $span) {
            file_put_contents($this->dir . '/spans', sprintf("%s %d\n", $span->getName(), getmypid()), FILE_APPEND);
        }

        return new CompletedFuture(true);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }
}
