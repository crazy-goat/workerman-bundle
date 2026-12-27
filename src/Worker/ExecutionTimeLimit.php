<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Http\DateHeader;
use CrazyGoat\WorkermanBundle\Http\FileStream;
use CrazyGoat\WorkermanBundle\Http\OutputCapture;
use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Http\RequestId;
use CrazyGoat\WorkermanBundle\Metrics\WorkerMetrics;
use CrazyGoat\WorkermanBundle\Util\ProcessTerminator;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Response;
use Workerman\Worker;

/**
 * @internal
 * @see docs/configuration.md#max-execution-time
 */
final class ExecutionTimeLimit
{
    private const SHUTDOWN_GRACE_SECONDS = 5;

    private const FLUSH_SECONDS = 1.0;

    private const TRACE_DEPTH = 8;

    private const DEFERRED_SIGNALS = [SIGINT, SIGTERM, SIGHUP, SIGTSTP, SIGQUIT, SIGUSR1, SIGUSR2, SIGIOT, SIGIO];

    private ?TcpConnection $connection = null;

    private ?Request $request = null;

    private bool $asyncSignals = false;

    /** @var array<int, callable> */
    private array $handlers = [];

    /** @var array<int, true> */
    private array $deferred = [];

    private int $queuedBytes = 0;

    private function __construct(
        private readonly int $seconds,
        private readonly string $serverName,
    ) {
    }

    public static function fromConfig(mixed $seconds, string $serverName): ?self
    {
        if ($seconds === null || $seconds === 0) {
            return null;
        }

        if (!\is_int($seconds) || $seconds < 0) {
            throw new \InvalidArgumentException(sprintf(
                'The "max_execution_time" option of the server "%s" must be a whole number of seconds, 0 or more, got %s.',
                $serverName,
                var_export($seconds, true),
            ));
        }

        return new self($seconds, $serverName);
    }

    /**
     * @param callable(TcpConnection, Request): mixed $handler
     */
    public function wrap(callable $handler, Worker $worker): callable
    {
        if (!\function_exists('pcntl_alarm') || !\function_exists('pcntl_async_signals')) {
            Worker::log(sprintf('[WARN] Server "%s": "max_execution_time" needs the pcntl functions; there is no limit.', $this->serverName));

            return $handler;
        }

        $onAlarm = function () use ($worker): void {
            if ($this->connection instanceof TcpConnection && $this->request instanceof Request) {
                $this->expire($this->connection, $this->request, $worker);
            }
        };
        $onSignal = function (int $signal): void {
            $this->deferred[$signal] = true;
        };

        return function (TcpConnection $connection, Request $request) use ($handler, $worker, $onAlarm, $onSignal): void {
            $started = hrtime(true);
            $this->connection = $connection;
            $this->request = $request;
            $this->queuedBytes = $this->queuedBytes($connection);
            $this->arm($onAlarm, $onSignal);
            try {
                $handler($connection, $request);
            } finally {
                $this->disarm();
            }

            if (hrtime(true) - $started > $this->seconds * 1_000_000_000) {
                $this->stopAfterOverrun($connection, $request, $worker);
            }
        };
    }

    private function arm(\Closure $onAlarm, \Closure $onSignal): void
    {
        $this->deferSignals($onSignal);

        pcntl_signal(SIGALRM, $onAlarm, false);
        $this->asyncSignals = pcntl_async_signals(true);
        pcntl_alarm($this->seconds);
    }

    private function disarm(): void
    {
        $this->connection = null;
        $this->request = null;
        pcntl_alarm(0);
        pcntl_async_signals($this->asyncSignals);

        foreach ($this->handlers as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }

        $deferred = $this->deferred;
        $this->handlers = $this->deferred = [];
        foreach (array_keys($deferred) as $signal) {
            posix_kill(posix_getpid(), $signal);
        }
    }

    private function deferSignals(\Closure $onSignal): void
    {
        foreach (self::DEFERRED_SIGNALS as $signal) {
            $handler = pcntl_signal_get_handler($signal);
            if (!\is_callable($handler)) {
                continue;
            }

            $this->handlers[$signal] = $handler;
            pcntl_signal($signal, $onSignal);
        }
    }

    private function expire(TcpConnection $connection, Request $request, Worker $worker): never
    {
        $this->connection = null;
        pcntl_signal(SIGALRM, SIG_DFL);
        pcntl_sigprocmask(SIG_UNBLOCK, [SIGALRM]);
        pcntl_alarm(self::SHUTDOWN_GRACE_SECONDS);

        try {
            WorkerMetrics::stopping('max_execution_time');
            $this->log($request, $worker, $this->trace(\array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::TRACE_DEPTH + 2), 1)));
            $this->answer($connection, $request);
            $this->flush($worker, $connection);
            OutputCapture::report();
        } finally {
            ProcessTerminator::terminate(0);
        }
    }

    private function stopAfterOverrun(TcpConnection $connection, Request $request, Worker $worker): void
    {
        WorkerMetrics::stopping('max_execution_time');
        $this->log($request, $worker, 'none, the request has ended');
        FileStream::closeAfter($connection);
        Worker::stopAll();
    }

    private function log(Request $request, Worker $worker, string $trace): void
    {
        Worker::log(sprintf(
            '[ERROR] Server "%s": max_execution_time of %d s exceeded by %s %s; worker %d stops. Trace: %s',
            $this->serverName,
            $this->seconds,
            $this->printable($request->method()),
            $this->printable($request->path()),
            $worker->id,
            $trace,
        ));
    }

    private function answer(TcpConnection $connection, Request $request): void
    {
        $connection->headers = [];
        $sent = $this->queuedBytes($connection) !== $this->queuedBytes
            || ($connection->context->streamSending ?? false) === true;
        if ($sent) {
            $connection->close();

            return;
        }

        $response = new Response(
            503,
            ['Content-Type' => 'text/plain', 'Connection' => 'close'],
            $request->method() === 'HEAD' ? '' : 'Service Unavailable',
        );
        $response->withProtocolVersion($request->protocolVersion());
        DateHeader::addTo($response);
        RequestId::addTo($response);
        $connection->send($response);
        FileStream::closeInStages($connection);
    }

    private function flush(Worker $worker, TcpConnection $answered): void
    {
        $deadline = microtime(true) + self::FLUSH_SECONDS;
        do {
            $pending = false;
            foreach ($worker->connections as $connection) {
                if ($connection instanceof TcpConnection && $connection->getSendBufferQueueSize() > 0) {
                    $connection->baseWrite();
                    $pending = true;
                }
            }
            if ($answered->getStatus() === TcpConnection::STATUS_ENDING) {
                $answered->baseRead($answered->getSocket());
                $pending = true;
            }
            if ($pending) {
                usleep(10_000);
            }
        } while ($pending && microtime(true) < $deadline);
    }

    private function queuedBytes(TcpConnection $connection): int
    {
        return $connection->bytesWritten + $connection->getSendBufferQueueSize();
    }

    private function printable(string $value): string
    {
        return substr((string) preg_replace('/[^\x21-\x7E]/', '?', $value), 0, 200);
    }

    /**
     * @param list<array{function: string, file?: string, line?: int, class?: string, type?: string}> $frames
     */
    private function trace(array $frames): string
    {
        $handler = array_shift($frames);
        $lines = isset($handler['file']) ? [sprintf('at %s:%d', $handler['file'], $handler['line'] ?? 0)] : [];
        foreach ($frames as $frame) {
            $lines[] = sprintf(
                '#%d %s %s()',
                \count($lines),
                isset($frame['file']) ? $frame['file'] . ':' . ($frame['line'] ?? 0) : '[internal]',
                ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'],
            );
        }

        return implode(' ', \array_slice($lines, 0, self::TRACE_DEPTH));
    }
}
