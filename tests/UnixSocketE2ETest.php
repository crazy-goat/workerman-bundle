<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/991
 */
#[Group('e2e')]
final class UnixSocketE2ETest extends TestCase
{
    private const APP = __DIR__ . '/Fixtures/unix_socket_app.php';

    private string $dir = '';

    private string $socket = '';

    protected function setUp(): void
    {
        if (\trim((string) \shell_exec('command -v curl')) === '') {
            self::markTestSkipped('The curl command is required.');
        }

        $this->dir = \sys_get_temp_dir() . '/wmb991-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir . '/a', 0700, true);
        \mkdir($this->dir . '/b', 0700);
        $this->socket = $this->dir . '/app.sock';
    }

    protected function tearDown(): void
    {
        if ($this->dir === '' || !\is_dir($this->dir)) {
            return;
        }

        foreach (['a', 'b'] as $instance) {
            if (\is_file($this->dir . '/' . $instance . '/workerman.pid')) {
                $this->command($instance, ['stop']);
            }
        }

        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    public function testServesReloadsAndStops(): void
    {
        $this->createStaleSocket();

        $this->start('a', '127.0.0.1');

        \clearstatcache();
        self::assertSame('socket', \filetype($this->socket));
        self::assertSame(0660, \fileperms($this->socket) & 0777);
        $first = $this->whoami();
        self::assertSame('203.0.113.7', $first['ip'], 'X-Forwarded-For from the trusted proxy');
        self::assertSame('127.0.0.1', $first['remote_addr']);
        self::assertTrue($first['secure']);
        self::assertSame('https://example.com/whoami', $first['url']);

        $inode = \fileinode($this->socket);
        $pid = $first['pid'];
        foreach ([['reload'], ['reload', '-g']] as $reload) {
            $this->command('a', $reload);
            self::assertTrue(Wait::until(function () use (&$pid): bool {
                $response = $this->curl();
                if ($response === null || $response['pid'] === $pid) {
                    return false;
                }
                $pid = $response['pid'];

                return true;
            }, 10), \implode(' ', $reload) . ' must replace the worker');
        }
        \clearstatcache();
        self::assertSame($inode, \fileinode($this->socket), 'A reload keeps the socket');

        $this->command('a', ['restart', '-d'], '127.0.0.1');
        self::assertTrue(Wait::until(function () use ($pid): bool {
            $response = $this->curl();

            return $response !== null && $response['pid'] !== $pid;
        }, 15), 'restart must start a new server on the socket');

        $this->command('a', ['stop']);

        self::assertTrue($this->waitForRemoval(), 'stop must remove the socket file');
    }

    public function testForwardedHeadersAreIgnoredWithoutTrustedProxies(): void
    {
        $this->start('a', '');

        $response = $this->whoami();

        self::assertSame('127.0.0.1', $response['ip']);
        self::assertFalse($response['secure']);

        $this->command('a', ['stop', '-g']);
        self::assertTrue($this->waitForRemoval(), 'A graceful stop must remove the socket file');
    }

    public function testRunningServerKeepsItsSocket(): void
    {
        $this->start('a', '');
        $inode = \fileinode($this->socket);

        $output = $this->command('b', ['start', '-d']);

        self::assertStringContainsString('Another server listens on the Unix socket', $output . $this->log('b'));
        \clearstatcache();
        self::assertSame($inode, \fileinode($this->socket));
        self::assertNotNull($this->curl());
    }

    public function testRegularFileIsNotRemoved(): void
    {
        \file_put_contents($this->socket, 'keep me');

        $output = $this->command('a', ['start', '-d']);

        self::assertStringContainsString('is not a socket', $output . $this->log('a'));
        self::assertSame('keep me', \file_get_contents($this->socket));
    }

    private function log(string $instance): string
    {
        return (string) \file_get_contents($this->dir . '/' . $instance . '/workerman.log');
    }

    private function createStaleSocket(): void
    {
        $server = \stream_socket_server('unix://' . $this->socket);
        self::assertIsResource($server);
        \fclose($server);
        self::assertSame('socket', \filetype($this->socket));
    }

    private function start(string $instance, string $trustedProxies): void
    {
        $output = $this->command($instance, ['start', '-d'], $trustedProxies);

        self::assertTrue(Wait::until(fn(): bool => $this->curl() !== null, 15), 'No response on the socket: ' . $output);
    }

    /**
     * @param list<string> $arguments
     */
    private function command(string $instance, array $arguments, string $trustedProxies = ''): string
    {
        $output = $this->dir . '/' . $instance . '/command.log';
        $process = \proc_open(
            [\PHP_BINARY, self::APP, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            [
                ...\getenv(),
                'APP_CACHE_DIR' => $this->dir . '/' . $instance . '/cache',
                'WMB_UNIX_RUNTIME_DIR' => $this->dir . '/' . $instance,
                'WMB_UNIX_SOCKET' => $this->socket,
                'WMB_UNIX_TRUSTED_PROXIES' => $trustedProxies,
            ],
        );
        self::assertIsResource($process);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 20), 'The command did not finish');
        \proc_close($process);

        return (string) \file_get_contents($output);
    }

    /**
     * @return array{ip: string, remote_addr: string, secure: bool, url: string, pid: int}
     */
    private function whoami(): array
    {
        $response = $this->curl();
        self::assertNotNull($response);

        return $response;
    }

    /**
     * @return array{ip: string, remote_addr: string, secure: bool, url: string, pid: int}|null
     */
    private function curl(): ?array
    {
        $body = \shell_exec(\sprintf(
            'curl --silent --fail --max-time 5 --unix-socket %s -H %s -H %s http://example.com/whoami',
            \escapeshellarg($this->socket),
            \escapeshellarg('X-Forwarded-For: 203.0.113.7'),
            \escapeshellarg('X-Forwarded-Proto: https'),
        ));

        return \is_string($body) ? \json_decode($body, true) : null;
    }

    private function waitForRemoval(): bool
    {
        return Wait::until(function (): bool {
            \clearstatcache();

            return !\file_exists($this->socket);
        }, 10);
    }
}
