<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\DataCollector\ExceptionDataCollector;
use Symfony\Component\HttpKernel\DataCollector\LoggerDataCollector;
use Symfony\Component\HttpKernel\DataCollector\RequestDataCollector;
use Symfony\Component\HttpKernel\DataCollector\TimeDataCollector;
use Symfony\Component\HttpKernel\Profiler\FileProfilerStorage;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1004
 */
#[Group('e2e')]
#[CoversNothing]
final class ProfilerE2ETest extends TestCase
{
    private const RUNNER = __DIR__ . '/Fixtures/profiler_e2e_runner.php';

    private string $workDir = '';

    private int $port = 0;

    /** @var resource|null */
    private $server;

    /** @var resource|null */
    private $connection;

    /** @var list<int> */
    private array $handledSignals = [];

    private bool $asyncSignals = false;

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->cleanUpOnSignal();
        $this->workDir = \sys_get_temp_dir() . '/workerman_1004_e2e_' . \bin2hex(\random_bytes(4));
        \mkdir($this->workDir, 0700);
        $this->port = $this->allocatePort();
        $this->startServer();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();

        foreach ($this->handledSignals as $signal) {
            \pcntl_signal($signal, SIG_DFL);
        }
        $this->handledSignals = [];

        if (\extension_loaded('pcntl')) {
            \pcntl_async_signals($this->asyncSignals);
        }
    }

    private function cleanUpOnSignal(): void
    {
        $this->asyncSignals = \pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM] as $signal) {
            if (\pcntl_signal_get_handler($signal) !== SIG_DFL) {
                continue;
            }
            \pcntl_signal($signal, function (int $signal): void {
                $this->cleanUp();
                \pcntl_signal($signal, SIG_DFL);
                \posix_kill((int) \getmypid(), $signal);
            });
            $this->handledSignals[] = $signal;
        }
    }

    private function cleanUp(): void
    {
        if ($this->connection !== null) {
            \fclose($this->connection);
            $this->connection = null;
        }
        $this->stopServer();
        if ($this->workDir !== '' && \is_dir($this->workDir)) {
            \exec('rm -rf ' . \escapeshellarg($this->workDir));
        }
    }

    public function testEveryRequestOfOneWorkerGetsItsOwnProfile(): void
    {
        $markers = ['/page/marker-one', '/page/marker-two', '/fail/marker-three', '/page/marker-four'];
        $responses = \array_map($this->get(...), $markers);

        self::assertSame([200, 200, 500, 200], \array_column($responses, 'status'));
        self::assertTrue(
            \str_contains($responses[0]['body'], 'sfwdt' . ($responses[0]['headers']['x-debug-token'] ?? '')),
            'The toolbar must be in the HTML page',
        );

        $pids = \array_column(\array_column($responses, 'headers'), 'x-worker-pid');
        self::assertCount(3, $pids);
        self::assertCount(1, \array_unique($pids), 'One worker must serve all requests, also after the exception');

        $tokens = \array_column(\array_column($responses, 'headers'), 'x-debug-token');
        self::assertCount(4, \array_unique($tokens), 'Every response needs its own X-Debug-Token');

        $startTimes = [];
        foreach ($tokens as $index => $token) {
            $marker = \basename($markers[$index]);
            $profile = $this->waitForProfile($token);

            $request = $profile->getCollector('request');
            self::assertInstanceOf(RequestDataCollector::class, $request);
            self::assertSame($marker, (string) $request->getRequestAttributes()->get('marker'));

            $logger = $profile->getCollector('logger');
            self::assertInstanceOf(LoggerDataCollector::class, $logger);
            $logs = \var_export($logger->getProcessedLogs(), true);
            self::assertTrue(\str_contains($logs, 'profiler marker ' . $marker), 'No log line in the profile of ' . $marker);

            $exception = $profile->getCollector('exception');
            self::assertInstanceOf(ExceptionDataCollector::class, $exception);
            self::assertSame($marker === 'marker-three', $exception->hasException());

            $data = \serialize($profile);
            foreach ($markers as $other) {
                if (\basename($other) !== $marker) {
                    self::assertFalse(
                        \str_contains($data, \basename($other)),
                        \sprintf('The profile of %s has data of %s', $marker, \basename($other)),
                    );
                }
            }

            $time = $profile->getCollector('time');
            self::assertInstanceOf(TimeDataCollector::class, $time);
            $startTimes[] = $time->getStartTime();
        }

        $sorted = \array_unique($startTimes);
        \sort($sorted);
        self::assertSame($sorted, $startTimes, 'The time panel must start at the request, not at the worker boot');

        $panel = $this->get('/_profiler/' . $tokens[1] . '?panel=logger');
        self::assertSame(200, $panel['status']);
        self::assertTrue(\str_contains($panel['body'], 'profiler marker marker-two'), 'No log line in the logger panel');
        self::assertFalse(\str_contains($panel['body'], 'marker-one'), 'The logger panel has data of another request');

        self::assertSame(200, $this->get('/_wdt/' . $tokens[1])['status']);
    }

    private function waitForProfile(string $token): Profile
    {
        $storage = new FileProfilerStorage('file:' . $this->workDir . '/profiler');
        $profile = null;
        Wait::until(static function () use ($storage, $token, &$profile): bool {
            \clearstatcache();
            $profile = $storage->read($token);

            return $profile instanceof \Symfony\Component\HttpKernel\Profiler\Profile;
        }, 10);
        self::assertInstanceOf(Profile::class, $profile, 'No saved profile for token ' . $token);

        return $profile;
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function get(string $path): array
    {
        if ($this->connection === null) {
            $connection = \fsockopen('127.0.0.1', $this->port, $errorCode, $errorMessage, 5);
            self::assertIsResource($connection, $errorMessage);
            \stream_set_timeout($connection, 10);
            $this->connection = $connection;
        }

        \fwrite($this->connection, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");

        $statusLine = (string) \fgets($this->connection);
        self::assertMatchesRegularExpression('#^HTTP/1\.1 \d{3} #', $statusLine, 'No response for ' . $path);

        $headers = [];
        while (($line = \rtrim((string) \fgets($this->connection))) !== '') {
            [$name, $value] = \explode(':', $line, 2);
            $headers[\strtolower($name)] = \trim($value);
        }

        $length = (int) ($headers['content-length'] ?? 0);
        $body = $length > 0 ? (string) \stream_get_contents($this->connection, $length) : '';
        self::assertSame($length, \strlen($body), 'Truncated body for ' . $path);

        return ['status' => (int) \substr($statusLine, 9, 3), 'headers' => $headers, 'body' => $body];
    }

    private function startServer(): void
    {
        $env = \array_merge(\getenv(), [
            'APP_ENV' => 'dev',
            'APP_DEBUG' => '1',
            'APP_RUNTIME_MODE' => 'web=1',
            'SHELL_VERBOSITY' => '3',
            'APP_CACHE_DIR' => $this->workDir . '/cache',
            'WMB_PROFILER_WORK_DIR' => $this->workDir,
            'WMB_PROFILER_LISTEN' => 'http://127.0.0.1:' . $this->port,
        ]);
        $output = ['file', $this->workDir . '/output.log', 'a'];
        $server = \proc_open([PHP_BINARY, self::RUNNER, 'start'], [1 => $output, 2 => $output], $pipes, null, $env);
        self::assertIsResource($server);
        $this->server = $server;

        $listening = Wait::until(function (): bool {
            $socket = @\fsockopen('127.0.0.1', $this->port, $errorCode, $errorMessage, 0.2);
            if ($socket === false) {
                return false;
            }
            \fclose($socket);

            return true;
        }, 30);
        if (!$listening) {
            $log = (string) \file_get_contents($this->workDir . '/output.log');
            $this->cleanUp();
            self::fail('The profiler test server did not start: ' . $log);
        }
    }

    private function stopServer(): void
    {
        $server = $this->server;
        if ($server === null) {
            return;
        }
        $this->server = null;

        \proc_terminate($server, SIGTERM);
        if (!Wait::until(static fn(): bool => !\proc_get_status($server)['running'], 10)) {
            \proc_terminate($server, SIGKILL);
        }
        \proc_close($server);
    }

    private function allocatePort(): int
    {
        $socket = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);

        return (int) \substr($name, (int) \strrpos($name, ':') + 1);
    }
}
