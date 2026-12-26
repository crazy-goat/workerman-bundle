<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Integration\OpenTelemetryFlusher;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Workerman\Worker;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1014
 */
#[RequiresPhpExtension('pcntl')]
final class OpenTelemetryFlusherTest extends TestCase
{
    private string $log = '';

    private string $previousLog = '';

    protected function setUp(): void
    {
        Globals::reset();
        $this->log = (string) \tempnam(\sys_get_temp_dir(), 'wmb1014');
        $this->previousLog = Worker::$logFile;
        Worker::$logFile = $this->log;
    }

    protected function tearDown(): void
    {
        Worker::$logFile = $this->previousLog;
        \unlink($this->log);
        Globals::reset();
    }

    public function testFlushSendsTheSpansOfARequestOneTime(): void
    {
        $exporter = new InMemoryExporter();
        $this->register($exporter);
        Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan()->end();
        self::assertCount(0, $exporter->getSpans());

        $flusher = new OpenTelemetryFlusher(5);
        $flusher->flush();
        $flusher->flush();

        self::assertCount(1, $exporter->getSpans());
    }

    public function testFlushKeepsTheAlarmOfTheProcess(): void
    {
        $handler = static function (): void {
        };
        \pcntl_signal(\SIGALRM, $handler);
        \pcntl_alarm(100);

        (new OpenTelemetryFlusher(5))->flush();

        self::assertSame($handler, \pcntl_signal_get_handler(\SIGALRM));
        self::assertGreaterThan(90, \pcntl_alarm(0));
        \pcntl_signal(\SIGALRM, \SIG_DFL);
    }

    public function testFlushThatThrowsIsLoggedWithoutTheExceptionMessage(): void
    {
        $exporter = $this->createMock(SpanExporterInterface::class);
        $exporter->method('forceFlush')->willThrowException(new \RuntimeException('secret span data'));
        $this->register($exporter);

        (new OpenTelemetryFlusher(5))->flush();

        $log = (string) \file_get_contents($this->log);
        self::assertStringContainsString('OpenTelemetry: cannot send the last spans: RuntimeException', $log);
        self::assertStringNotContainsString('secret', $log);
    }

    public function testFlushBeforeForkDoesNotBuildAProvider(): void
    {
        $built = 0;
        Globals::registerInitializer(static function (Configurator $configurator) use (&$built): Configurator {
            ++$built;

            return $configurator;
        });

        (new OpenTelemetryFlusher(5))->flushBeforeFork();

        self::assertSame(0, $built);
    }

    public function testFlushBeforeForkSendsTheSpansOfTheParent(): void
    {
        $exporter = new InMemoryExporter();
        $this->register($exporter);
        Globals::tracerProvider()->getTracer('test')->spanBuilder('parent')->startSpan()->end();

        (new OpenTelemetryFlusher(5))->flushBeforeFork();

        self::assertCount(1, $exporter->getSpans());
    }

    private function register(SpanExporterInterface $exporter): void
    {
        $provider = new TracerProvider(new BatchSpanProcessor($exporter, Clock::getDefault(), scheduledDelayMillis: 3_600_000));
        Globals::registerInitializer(static fn(Configurator $configurator): Configurator => $configurator->withTracerProvider($provider));
    }
}
