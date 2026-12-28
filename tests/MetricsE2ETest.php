<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1310
 */
#[Group('e2e')]
final class MetricsE2ETest extends WorkerTimeTestCase
{
    private const WORKER = '{server="time",worker="0"}';

    private int $port = 0;

    public function testTheEndpointServesThePrometheusTextFormat(): void
    {
        $this->startWithMetrics();
        $this->exchange('/pid');
        $this->exchange('/pid?token=secret-value');

        $response = $this->scrapeUntil('workerman_requests_total' . self::WORKER . ' 2');

        self::assertStringStartsWith('HTTP/1.1 200 ', $response);
        self::assertStringContainsString("\r\nContent-Type: text/plain; version=0.0.4; charset=utf-8\r\n", $response);
        $body = explode("\r\n\r\n", $response, 2)[1];
        self::assertStringEndsWith("\n", $body);
        foreach (explode("\n", rtrim($body, "\n")) as $line) {
            self::assertMatchesRegularExpression('/^(# (HELP|TYPE) workerman_[a-z_]+ .+|workerman_[a-z_]+\{server="time",worker="0"(,reason="[a-z_]+")?\} \d+)$/D', $line);
        }
        self::assertStringContainsString("# TYPE workerman_requests_total counter\n", $body);
        self::assertMatchesRegularExpression('/^workerman_worker_memory_bytes\{[^}]+\} [1-9]\d{5,}$/m', $body);
        self::assertStringContainsString('workerman_worker_restarts_total' . self::WORKER . " 0\n", $body);
        self::assertStringNotContainsString('secret-value', $body);
        self::assertStringNotContainsString('/pid', $body);
        self::assertStringStartsWith('HTTP/1.1 404 ', $this->scrape('/'));
        self::assertSame([], glob($this->dir . '/workerman.shared-*'));
    }

    public function testABusyWorkerDoesNotBlockTheScrape(): void
    {
        $this->startWithMetrics();
        $busy = $this->connect();
        \fwrite($busy, "GET /stuck HTTP/1.1\r\nHost: x\r\n\r\n");

        $response = $this->scrapeUntil('workerman_connections' . self::WORKER);

        self::assertStringStartsWith('HTTP/1.1 200 ', $response);
        $read = [$busy];
        $write = $except = null;
        self::assertSame(0, \stream_select($read, $write, $except, 0), 'The worker is still busy');
        \fclose($busy);
    }

    public function testCountersAndReloadReasonsSurviveANewWorker(): void
    {
        $this->startWithMetrics(['reload_strategy' => ['max_requests' => ['active' => true, 'requests' => 2, 'dispersion' => 0]]]);
        $this->exchange('/pid');
        $this->exchange('/pid');
        $this->waitForWorkers(2);
        $this->command(['reload']);
        $this->waitForWorkers(3);
        $this->exchange('/pid');

        $response = $this->scrapeUntil('workerman_requests_total' . self::WORKER . ' 3');

        self::assertStringContainsString('workerman_worker_restarts_total' . self::WORKER . " 2\n", $response);
        self::assertStringContainsString('workerman_worker_reloads_total{server="time",worker="0",reason="max_requests"} 1' . "\n", $response);
        self::assertStringContainsString('workerman_worker_reloads_total{server="time",worker="0",reason="reload"} 1' . "\n", $response);
    }

    public function testAKilledWorkerCountsAsARestart(): void
    {
        $this->startWithMetrics(['hard_execution_time' => 1]);

        $this->exchange('/stuck');

        $this->waitForWorkers(2);
        $this->scrapeUntil('workerman_worker_restarts_total' . self::WORKER . ' 1');
    }

    public function testAWorkerKeepsOnlyItsOwnFilesAndAProcessItStartsGetsNone(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Needs /proc.');
        }

        $this->startWithMetrics(['processes' => 3, 'hard_execution_time' => 60]);

        self::assertStringEndsWith("\r\n\r\n2 0", $this->exchange('/descriptors'), 'One file for the metrics, one for the time limit');
    }

    public function testTheEndpointIsOffByDefault(): void
    {
        $this->port = $this->freePort();
        $this->start(['metrics' => ['enabled' => true, 'listen' => '127.0.0.1:' . $this->port]]);
        self::assertStringStartsWith('HTTP/1.1 200 ', $this->scrape('/metrics'));
        $this->command(['stop']);
        \unlink($this->dir . '/started');
        \exec('rm -rf ' . \escapeshellarg($this->dir . '/cache'));

        $this->start([]);

        self::assertFalse(@\stream_socket_client('tcp://127.0.0.1:' . $this->port, $code, $error, 1.0));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function startWithMetrics(array $options = []): void
    {
        $this->port = $this->freePort();
        $this->start($options + ['metrics' => ['enabled' => true, 'listen' => '127.0.0.1:' . $this->port]]);
    }

    private function freePort(): int
    {
        $socket = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($socket);
        $name = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);

        return (int) \substr($name, (int) \strrpos($name, ':') + 1);
    }

    private function scrape(string $path): string
    {
        $socket = false;
        Wait::until(function () use (&$socket): bool {
            $socket = @\stream_socket_client('tcp://127.0.0.1:' . $this->port);

            return $socket !== false;
        }, 10);
        self::assertIsResource($socket, $this->log());
        \stream_set_timeout($socket, 5);
        \fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: x\r\n\r\n");
        $response = (string) \stream_get_contents($socket);
        \fclose($socket);

        return $response;
    }

    private function scrapeUntil(string $line): string
    {
        $response = '';
        self::assertTrue(Wait::until(function () use (&$response, $line): bool {
            $response = $this->scrape('/metrics');

            return str_contains($response, $line);
        }, 15), $response . $this->log());

        return $response;
    }
}
