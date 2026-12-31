<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\TestCase;

abstract class WorkerTimeTestCase extends TestCase
{
    private const APP = __DIR__ . '/Fixtures/worker_time_app.php';

    protected string $dir = '';

    protected function setUp(): void
    {
        $this->dir = (\getenv('WMB_TEST_TMP') ?: \sys_get_temp_dir()) . '/wmbt-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        if (\is_file($this->dir . '/workerman.pid')) {
            $this->command(['stop']);
        }

        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function start(array $options): int
    {
        \file_put_contents($this->dir . '/config.json', \json_encode($options, \JSON_THROW_ON_ERROR));
        $output = $this->command(['start', '-d']);

        self::assertTrue(Wait::until(fn(): bool => $this->workers() !== [], 15), 'The worker did not start: ' . $output . $this->log());

        return $this->workers()[0];
    }

    /**
     * @return list<int>
     */
    protected function workers(): array
    {
        \clearstatcache();
        $file = $this->dir . '/started';

        return \is_file($file) ? \array_map(intval(...), \file($file, \FILE_IGNORE_NEW_LINES) ?: []) : [];
    }

    protected function waitForWorkers(int $count): void
    {
        self::assertTrue(Wait::until(fn(): bool => \count($this->workers()) >= $count, 20), 'No new worker: ' . $this->log());
    }

    protected function log(): string
    {
        return \is_file($this->dir . '/workerman.log') ? (string) \file_get_contents($this->dir . '/workerman.log') : '';
    }

    /**
     * @return resource
     */
    protected function connect()
    {
        $socket = false;
        Wait::until(function () use (&$socket): bool {
            $socket = @\stream_socket_client('unix://' . $this->dir . '/app.sock');

            return $socket !== false;
        }, 10);
        self::assertIsResource($socket);
        \stream_set_timeout($socket, 15);

        return $socket;
    }

    protected function exchange(string ...$targets): string
    {
        $socket = $this->connect();
        $requests = '';
        foreach ($targets as $index => $target) {
            $close = $index === \count($targets) - 1 ? "Connection: close\r\n" : '';
            $requests .= "GET $target HTTP/1.1\r\nHost: x\r\n$close\r\n";
        }

        \fwrite($socket, $requests);
        $response = (string) \stream_get_contents($socket);
        \fclose($socket);

        return $response;
    }

    /**
     * @param list<string> $arguments
     */
    protected function command(array $arguments): string
    {
        $output = $this->dir . '/command.log';
        $process = \proc_open(
            [\PHP_BINARY, self::APP, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            [...\getenv(), 'WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE' => '1', 'APP_CACHE_DIR' => $this->dir . '/cache', 'WMB_TIME_DIR' => $this->dir, 'WMB_TEST_ONE_SECOND' => '1'],
        );
        self::assertIsResource($process);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 20), 'The command did not finish');
        \proc_close($process);

        return (string) \file_get_contents($output);
    }
}
