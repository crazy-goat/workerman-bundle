<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Integration\SentryRequestScope;
use CrazyGoat\WorkermanBundle\Integration\TelemetryFlusher;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Workerman\Worker;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1014
 */
#[RequiresPhpExtension('pcntl')]
final class TelemetryFlusherTest extends TestCase
{
    private string $log = '';

    private string $previousLog = '';

    private bool $previousDaemonize = false;

    protected function setUp(): void
    {
        Globals::reset();
        $this->log = (string) \tempnam(\sys_get_temp_dir(), 'wmb1014');
        $this->previousLog = Worker::$logFile;
        Worker::$logFile = $this->log;
        $this->previousDaemonize = Worker::$daemonize;
        Worker::$daemonize = true;
    }

    protected function tearDown(): void
    {
        Worker::$logFile = $this->previousLog;
        Worker::$daemonize = $this->previousDaemonize;
        \unlink($this->log);
        Globals::reset();
    }

    public function testForceFlushSendsEachSpanOneTimeAndKeepsCollecting(): void
    {
        $exporter = new InMemoryExporter();
        $this->register($exporter);
        $this->endSpan();
        self::assertCount(0, $exporter->getSpans());

        $flusher = new TelemetryFlusher(5);
        $flusher->forceFlush();
        $flusher->forceFlush();
        self::assertCount(1, $exporter->getSpans());

        $this->endSpan();
        $flusher->forceFlush();
        self::assertCount(2, $exporter->getSpans());
    }

    public function testShutdownSendsTheSpansAndTheProviderCollectsNoMore(): void
    {
        $exporter = $this->createMock(SpanExporterInterface::class);
        $exporter->expects(self::once())->method('export')->willReturn(new CompletedFuture(true));
        $exporter->expects(self::once())->method('shutdown')->willReturn(true);
        $this->register($exporter);
        $this->endSpan();

        $flusher = new TelemetryFlusher(5);
        $flusher->shutdown();
        $this->endSpan();
        $flusher->shutdown();
    }

    public function testTheSendRunsWithTheAlarmAndTheMarkerAndThenRestoresTheProcess(): void
    {
        $marker = $this->log . '.marker';
        $seen = [];
        $exporter = $this->createMock(SpanExporterInterface::class);
        $exporter->method('forceFlush')->willReturn(true);
        $exporter->method('shutdown')->willReturnCallback(static function () use ($marker, &$seen): bool {
            $seen = [\pcntl_signal_get_handler(\SIGALRM), \is_file($marker)];

            return true;
        });
        $this->register($exporter);
        $handler = static function (): void {
        };
        \pcntl_signal(\SIGALRM, $handler);
        \pcntl_alarm(100);

        (new TelemetryFlusher(5))->shutdown($marker);

        self::assertSame([\SIG_DFL, true], $seen);
        self::assertFileDoesNotExist($marker);
        self::assertSame($handler, \pcntl_signal_get_handler(\SIGALRM));
        self::assertGreaterThan(90, \pcntl_alarm(0));
        \pcntl_signal(\SIGALRM, \SIG_DFL);
    }

    public function testWithoutAProviderNothingChanges(): void
    {
        $marker = $this->log . '.marker';
        $handler = static function (): void {
        };
        \pcntl_signal(\SIGALRM, $handler);
        \pcntl_alarm(100);

        (new TelemetryFlusher(5))->forceFlush();
        (new TelemetryFlusher(5))->shutdown($marker);

        self::assertFileDoesNotExist($marker);
        self::assertSame($handler, \pcntl_signal_get_handler(\SIGALRM));
        self::assertGreaterThan(90, \pcntl_alarm(0));
        self::assertSame('', \file_get_contents($this->log));
        \pcntl_signal(\SIGALRM, \SIG_DFL);
    }

    public function testAFlushThatThrowsIsLoggedWithoutTheExceptionMessage(): void
    {
        $exporter = $this->createMock(SpanExporterInterface::class);
        $exporter->method('forceFlush')->willThrowException(new \RuntimeException('secret span data'));
        $this->register($exporter);

        (new TelemetryFlusher(5))->forceFlush();

        $log = (string) \file_get_contents($this->log);
        self::assertStringContainsString('OpenTelemetry: cannot send the last spans: RuntimeException', $log);
        self::assertStringNotContainsString('secret', $log);
    }

    public function testTheSentryLogsAreSentWithTheAlarmAlsoWithoutOpenTelemetry(): void
    {
        $handlers = [];
        $transport = $this->createMock(TransportInterface::class);
        $transport->method('send')->willReturnCallback(static function (Event $event) use (&$handlers): Result {
            $handlers[] = \pcntl_signal_get_handler(\SIGALRM);

            return new Result(ResultStatus::success(), $event);
        });
        $transport->method('close')->willReturn(new Result(ResultStatus::success()));
        \Sentry\init(['default_integrations' => false, 'enable_logs' => true, 'transport' => $transport]);
        \Sentry\logger()->info('buffered');
        $handler = static function (): void {
        };
        \pcntl_signal(\SIGALRM, $handler);

        (new TelemetryFlusher(5, new SentryRequestScope(), false))->shutdown();

        self::assertSame([\SIG_DFL], $handlers);
        self::assertSame($handler, \pcntl_signal_get_handler(\SIGALRM));
        \pcntl_signal(\SIGALRM, \SIG_DFL);
    }

    public function testRecordsOfTheParentAreDroppedWithoutASend(): void
    {
        $sent = [];
        $transport = $this->createMock(TransportInterface::class);
        $transport->method('send')->willReturnCallback(static function (Event $event) use (&$sent): Result {
            foreach ($event->getLogs() as $log) {
                $sent[] = $log->getBody();
            }
            foreach ($event->getMetrics() as $metric) {
                $sent[] = $metric->getName();
            }
            if ($event->getLogs() === [] && $event->getMetrics() === []) {
                $sent[] = $event->getType() . ' ' . \implode(',', $event->getTags());
            }

            return new Result(ResultStatus::success(), $event);
        });
        $transport->method('close')->willReturn(new Result(ResultStatus::success()));
        \Sentry\init(['default_integrations' => false, 'enable_logs' => true, 'send_client_reports' => true, 'transport' => $transport]);
        \Sentry\SentrySdk::getIsolationScope()->setTag('kept', 'yes');
        \Sentry\logger()->info('parent log');
        \Sentry\metrics()->count('parent metric', 1);
        $flusher = new TelemetryFlusher(5, new SentryRequestScope(), false);

        $flusher->discardInherited();
        self::assertSame([], $sent);
        \Sentry\logger()->info('child log');
        \Sentry\metrics()->count('child metric', 1);
        $flusher->shutdown();
        \Sentry\captureMessage('child event');

        self::assertSame(['child log', 'child metric', 'event yes'], $sent);
    }

    public function testSendOnStopKeepsTheCallbackOfTheProcess(): void
    {
        $exporter = new InMemoryExporter();
        $this->register($exporter);
        $this->endSpan();
        $calls = 0;
        $worker = (new \ReflectionClass(Worker::class))->newInstanceWithoutConstructor();
        $worker->onWorkerStop = static function () use (&$calls): void {
            ++$calls;
        };

        (new TelemetryFlusher(5))->sendOnStop($worker);
        self::assertIsCallable($worker->onWorkerStop);
        ($worker->onWorkerStop)($worker);

        self::assertSame(1, $calls);
        self::assertCount(1, $exporter->getSpans());
    }

    private function endSpan(): void
    {
        Globals::tracerProvider()->getTracer('test')->spanBuilder('span')->startSpan()->end();
    }

    private function register(SpanExporterInterface $exporter): void
    {
        $provider = new TracerProvider(new BatchSpanProcessor($exporter, Clock::getDefault(), scheduledDelayMillis: 3_600_000));
        Globals::registerInitializer(static fn(Configurator $configurator): Configurator => $configurator->withTracerProvider($provider));
    }
}
