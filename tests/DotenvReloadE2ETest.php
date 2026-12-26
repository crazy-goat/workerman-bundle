<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1011
 */
#[Group('e2e')]
final class DotenvReloadE2ETest extends TestCase
{
    use CleansUpOnSignal;

    private string $dir = '';

    /** @var list<string> */
    private array $command = [];

    /** @var list<string> */
    private array $stop = [];

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/wmb1011-' . \bin2hex(\random_bytes(4));
        foreach (['src', 'config', 'var'] as $sub) {
            \mkdir($this->dir . '/' . $sub, 0700, true);
        }
        \file_put_contents($this->dir . '/.env', "APP_ENV=dev\nWMB_VALUE=one\nWMB_REAL=file\n");
        $this->cleanUpOnSignal();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->restoreSignalHandlers();
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function startProvider(): iterable
    {
        yield 'runtime' => ['dotenv_app.php', ['start', '-d'], ['stop']];
        yield 'console' => ['dotenv_console.php', ['workerman:server', 'start', '-d'], ['workerman:server', 'stop']];
    }

    /**
     * @param list<string> $start
     * @param list<string> $stop
     */
    #[DataProvider('startProvider')]
    public function testChangedEnvLocalIsVisibleAfterReload(string $script, array $start, array $stop): void
    {
        $this->command = [\PHP_BINARY, __DIR__ . '/Fixtures/' . $script];
        $this->stop = $stop;
        $output = $this->run_($start);

        self::assertTrue(Wait::until(fn(): bool => $this->request() !== null, 15), 'No response: ' . $output);
        self::assertTrue(
            Wait::until(fn(): bool => \str_contains((string) @\file_get_contents($this->dir . '/var/workerman.log'), '[FileMonitor] started'), 10),
            'The file monitor did not start',
        );
        $first = $this->request();
        self::assertNotNull($first);
        self::assertSame(['one', 'one', 'real'], [$first['param'], $first['server'], $first['real']]);
        $this->assertBackgroundValue('one');

        \usleep(200_000);
        \file_put_contents($this->dir . '/.env.local', "WMB_VALUE=two\nWMB_REAL=local\n");

        $response = null;
        Wait::until(function () use (&$response): bool {
            $response = $this->request();

            return ($response['param'] ?? null) === 'two';
        }, 15);

        self::assertNotNull($response);
        self::assertSame('two', $response['param'], '%env()% must read the new value');
        self::assertSame('two', $response['server']);
        self::assertSame('real', $response['real'], 'A real environment variable wins over the dotenv files');
        $this->assertBackgroundValue('two');
    }

    private function assertBackgroundValue(string $expected): void
    {
        foreach (['task', 'process'] as $name) {
            $file = $this->dir . '/var/' . $name . '.value';
            Wait::until(static fn(): bool => @\file_get_contents($file) === $expected, 15);

            self::assertSame($expected, @\file_get_contents($file), 'The ' . $name . ' must see the value');
        }
    }

    /**
     * @param list<string> $arguments
     */
    private function run_(array $arguments): string
    {
        $env = \getenv();
        unset($env['APP_ENV'], $env['APP_DEBUG'], $env['APP_CACHE_DIR'], $env['SYMFONY_DOTENV_VARS'], $env['SYMFONY_DOTENV_PATH'], $env['WMB_VALUE'], $env['APP_RUNTIME']);

        $output = $this->dir . '/var/command.log';
        $process = \proc_open(
            [...$this->command, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            [
                ...$env,
                'WMB_DOTENV_APP_DIR' => $this->dir,
                'WMB_REAL' => 'real',
            ],
        );
        self::assertIsResource($process);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 20), 'The command did not finish');
        \proc_close($process);

        return (string) \file_get_contents($output);
    }

    /**
     * @return array{param: string, server: string, real: string, pid: int}|null
     */
    private function request(): ?array
    {
        $client = @\stream_socket_client('unix://' . $this->dir . '/var/app.sock', $errorCode, $errorMessage, 2);
        if ($client === false) {
            return null;
        }

        \stream_set_timeout($client, 5);
        \fwrite($client, "GET /value HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        $head = '';
        while (($line = \fgets($client)) !== false && $line !== "\r\n") {
            $head .= $line;
        }
        $length = \preg_match('/^Content-Length: (\d+)/mi', $head, $matches) === 1 ? (int) $matches[1] : 0;
        $body = $length > 0 ? (string) \stream_get_contents($client, $length) : '';
        \fclose($client);

        return \json_decode($body, true);
    }

    private function cleanUp(): void
    {
        if (!\is_dir($this->dir)) {
            return;
        }

        if (\is_file($this->dir . '/var/workerman.pid')) {
            $this->run_($this->stop);
        }

        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }
}
