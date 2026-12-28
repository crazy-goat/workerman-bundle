<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\Fixtures\OutputKernel;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('e2e')]
final class OutputCaptureE2ETest extends TestCase
{
    use CleansUpOnSignal;
    use RunsProbeServer;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function outputs(): iterable
    {
        yield 'echo' => ['/output?kind=echo', 'from-controller'];
        yield 'warning on the screen' => ['/output?kind=warning', 'from-warning'];
        yield 'buffers left open' => ['/output?kind=left-open', 'outer-left inner-left'];
        yield 'one buffer closed too many' => ['/output?kind=closed-one', 'after-one'];
        yield 'exception after output' => ['/output?kind=throw', 'before-throw'];
        yield 'terminate listener' => ['/output?terminate=1', 'from-terminate'];
    }

    #[DataProvider('outputs')]
    public function testSessionStartsAfterOutput(string $target, string $text): void
    {
        $this->startOutputServer();

        $this->request('GET', $target);

        $this->assertSessionStarts();
        self::assertMatchesRegularExpression('~application output during GET /output were not sent to the client: .*' . preg_quote($text, '~') . '~', $this->log());
        $shown = array_values(preg_grep('~^(?!PHP Warning:).*' . preg_quote($text, '~') . '~', explode("\n", $this->terminal())) ?: []);
        self::assertCount(1, $shown, $this->terminal());
        self::assertStringContainsString('were not sent to the client: ', $shown[0]);
    }

    public function testSessionStartsAfterTheApplicationClosedAllBuffers(): void
    {
        $this->startOutputServer();

        $this->request('GET', '/output?kind=closed-all');
        $this->request('GET', '/output?kind=echo');

        $this->assertSessionStarts();
        self::assertStringContainsString('from-controller', $this->log());
    }

    public function testSessionStartsInTheEdgeCase(): void
    {
        $this->startOutputServer();

        $this->request('GET', '/output?' . implode('&', range(0, 1100)));

        $this->assertSessionStarts();
    }

    public function testOutputOfAWorkerStartListenerIsLogged(): void
    {
        $this->startOutputServer(['WMB_PROBE_BOOT_OUTPUT' => '1']);

        $this->assertSessionStarts();
        self::assertStringContainsString('outside a request were not sent to the client: from-start-listener', $this->log());
    }

    public function testOutputOfATimerIsLoggedWithTheNextRequest(): void
    {
        $this->startOutputServer(['WMB_PROBE_BOOT_OUTPUT' => '1']);
        usleep(300_000);

        $this->assertSessionStarts();
        self::assertStringContainsString('outside a request were not sent to the client: from-timer', $this->log());
    }

    public function testOutputWithExitAndShutdownFunctionIsLogged(): void
    {
        $this->startOutputServer();

        $client = $this->connect();
        fwrite($client, "GET /output?kind=exit HTTP/1.1\r\nHost: localhost\r\n\r\n");

        $this->assertLogged('before-exit from-shutdown');
    }

    public function testOutputBeforeTheExecutionTimeLimitIsLogged(): void
    {
        $this->startOutputServer();

        self::assertStringStartsWith('HTTP/1.1 503', $this->request('GET', '/output?kind=busy')['head']);

        $this->assertLogged('before-limit');
    }

    public function testOneEscapedAndLimitedLineIsLogged(): void
    {
        $this->startOutputServer();

        $this->request('GET', '/output?kind=lines');
        $this->request('GET', '/output?kind=long');
        $this->request('GET', '/output?kind=bytes');
        $this->assertSessionStarts();

        self::assertStringContainsString('first\n2026-01-01 00:00:00 pid:1 second\r\x1b[2J', $this->log());
        self::assertStringContainsString('1000000 bytes', $this->log());
        self::assertStringContainsString('client: \xff\x00\x9b', $this->log());
        foreach (explode("\n", $this->log()) as $line) {
            self::assertLessThan(2300, \strlen($line));
        }
    }

    public function testForegroundDebugModeShowsTheTextOnceOnTheTerminalOnly(): void
    {
        $this->startOutputServer(['WMB_PROBE_DEBUG' => '1']);

        $this->request('GET', '/output?kind=echo');
        $this->assertSessionStarts();

        self::assertSame(1, substr_count($this->terminal(), 'from-controller'), $this->terminal());
        self::assertStringContainsString("during GET /output were not sent to the client:\nfrom-controller\n", $this->terminal());
        self::assertStringNotContainsString('from-controller', $this->log());
    }

    public function testWorkerIsReplacedWhenOutputPassesTheBuffers(): void
    {
        $this->startOutputServer();

        $this->request('GET', '/output?kind=closed-all-echo');

        self::assertTrue(Wait::until(fn(): bool => substr_count($this->log(), '"probed" started') === 2, 15), $this->log());
        $this->assertSessionStarts();
        self::assertSame(1, substr_count($this->log(), 'so PHP says that the headers are sent'), $this->log());
    }

    public function testForkedProcessDoesNotLogTheTextAgain(): void
    {
        $this->startOutputServer();

        $this->request('GET', '/output?kind=fork');
        $this->assertSessionStarts();

        self::assertSame(1, substr_count($this->log(), 'before-fork'), $this->log());
    }

    public function testPendingTextIsLoggedWhenTheWorkerStops(): void
    {
        $this->startOutputServer(['WMB_PROBE_BOOT_OUTPUT' => '1']);
        usleep(300_000);
        self::assertStringNotContainsString('from-timer', $this->log());

        $this->stopServer();

        $this->assertLogged('from-timer');
    }

    public function testPendingTextIsLoggedAtAReload(): void
    {
        $this->startOutputServer(['WMB_PROBE_BOOT_OUTPUT' => '1']);
        usleep(300_000);
        self::assertStringNotContainsString('from-timer', $this->log());

        self::assertNotNull($this->server);
        posix_kill(proc_get_status($this->server)['pid'], \SIGUSR1);

        $this->assertLogged('from-timer');
    }

    public function testStreamedResponseContainsOnlyItsOwnOutput(): void
    {
        $this->startOutputServer();
        $client = $this->connect();

        fwrite($client, "GET /stream HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $response = '';
        while (!str_ends_with($response, "0\r\n\r\n")) {
            $chunk = fread($client, 8192);
            self::assertNotEmpty($chunk);
            $response .= $chunk;
        }

        self::assertStringNotContainsString('before-stream', $response);
        self::assertStringContainsString("\r\n\r\n9\r\nstreamed \r\n4\r\nbody\r\n0\r\n\r\n", str_replace("d\r\nstreamed body", "9\r\nstreamed \r\n4\r\nbody", $response));
        $this->assertSessionStarts();
    }

    public function testEarlyHintsAreSentAfterOutput(): void
    {
        $this->startOutputServer();
        $client = $this->connect();

        $this->request('GET', '/output?kind=echo', client: $client);

        foreach (['/hints?echo=1', '/hints'] as $target) {
            fwrite($client, "GET {$target} HTTP/1.1\r\nHost: localhost\r\n\r\n");
            self::assertSame("HTTP/1.1 103 Early Hints\r\n", fgets($client));
            $this->read($client);
            self::assertSame('hinted', $this->read($client)['body']);
        }
    }

    /**
     * @param array<string, string> $environment
     */
    private function startOutputServer(array $environment = []): void
    {
        $this->start(['WMB_PROBE_KERNEL' => OutputKernel::class, ...$environment]);
    }

    private function assertSessionStarts(): void
    {
        $first = $this->request('GET', '/session');
        self::assertSame('count 1', $first['body'], $this->log() . $this->terminal());
        preg_match('/^Set-Cookie: (PHPSESSID=[^;]+)/mi', $first['head'], $cookie);
        $session = $cookie[1] ?? '';
        self::assertNotSame('', $session, $first['head']);
        self::assertSame('count 2', $this->request('GET', '/session', "Cookie: {$session}\r\n")['body']);
    }

    private function assertLogged(string $text): void
    {
        self::assertTrue(Wait::until(fn(): bool => str_contains($this->log(), 'sent to the client: ' . $text), 15), $this->log());
    }

    private function log(): string
    {
        return (string) file_get_contents($this->dir . '/workerman.log');
    }

    private function terminal(): string
    {
        return (string) file_get_contents($this->dir . '/server.log');
    }
}
