<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/921
 */
#[Group('e2e')]
final class HealthCheckE2ETest extends TestCase
{
    use CleansUpOnSignal;
    use RunsProbeServer;

    public function testGetAndHeadAreAnsweredBeforeTheMiddlewaresFilesAndRoutes(): void
    {
        \file_put_contents($this->dir . '/public/_health', 'from a file');
        $this->start();

        $client = $this->connect();
        foreach (['/_health', '/_health?probe=1'] as $target) {
            $get = $this->request('GET', $target, client: $client);
            self::assertStringStartsWith('HTTP/1.1 200 ', $get['head']);
            self::assertSame("OK\n", $get['body']);
            self::assertStringContainsString("Cache-Control: no-store\r\n", $get['head']);
            self::assertSame(1, \preg_match_all('/^Date: \w{3}, \d{2} \w{3} \d{4} [\d:]{8} GMT\r?$/m', $get['head']));
            self::assertStringNotContainsString('X-Middleware', $get['head']);
        }

        $head = $this->request('HEAD', '/_health', client: $client);
        self::assertStringStartsWith('HTTP/1.1 200 ', $head['head']);
        self::assertStringContainsString("Content-Length: 3\r\n", $head['head']);

        $next = $this->request('GET', '/app', client: $client);
        self::assertStringStartsWith('app ', $next['body']);
        self::assertStringContainsString("X-Middleware: 1\r\n", $next['head']);
    }

    public function testOtherMethodsAndPathsGoToTheApplication(): void
    {
        $this->start();

        foreach ([['POST', '/_health'], ['GET', '/app']] as [$method, $path]) {
            $response = $this->request($method, $path, $method === 'POST' ? "Content-Length: 0\r\n" : '');
            self::assertStringStartsWith('app ', $response['body'], $method . ' ' . $path);
        }

        foreach (['/_health/', '/_Health', '//_health', '/_healt'] as $path) {
            $response = $this->request('GET', $path);
            self::assertNotSame("OK\n", $response['body'], $path);
            self::assertStringContainsString("X-Middleware: 1\r\n", $response['head'], $path);
        }
    }

    public function testProbesDoNotCountForMaxRequests(): void
    {
        $this->start(['WMB_PROBE_MAX_REQUESTS' => '3']);
        $first = $this->request('GET', '/app')['body'];

        for ($i = 0; $i < 10; ++$i) {
            $this->request('GET', '/_health');
        }

        self::assertSame($first, $this->request('GET', '/app')['body']);
    }

    public function testConnectionCloseIsHonoured(): void
    {
        $this->start();
        $client = $this->connect();

        $response = $this->request('GET', '/_health', "Connection: close\r\n", $client);

        self::assertStringContainsString("Connection: close\r\n", $response['head']);
        self::assertSame('', \stream_get_contents($client));
    }

    public function testItAnswersOnAUnixSocket(): void
    {
        $this->start(unixSocket: true);

        self::assertSame("OK\n", $this->request('GET', '/_health')['body']);
    }

    public function testItAnswersAfterAProxyProtocolHeader(): void
    {
        $this->start(['WMB_PROBE_PROXY' => '1']);
        $client = $this->connect();
        \fwrite($client, "PROXY TCP4 203.0.113.7 10.0.0.1 51234 80\r\n");

        self::assertSame("OK\n", $this->request('GET', '/_health', client: $client)['body']);
    }

    public function testItAnswers503WhileTheWorkerStops(): void
    {
        $this->start();
        $client = $this->connect();
        self::assertStringStartsWith('HTTP/1.1 200 ', $this->request('GET', '/_health', client: $client)['head']);
        $server = $this->server;
        self::assertNotNull($server);

        \proc_terminate($server, \SIGQUIT);

        $deadline = \time() + 20;
        do {
            \usleep(50_000);
            $response = $this->request('GET', '/_health', client: $client);
        } while (\str_starts_with($response['head'], 'HTTP/1.1 200 ') && \time() < $deadline);

        self::assertStringStartsWith('HTTP/1.1 503 ', $response['head']);
        self::assertSame("Stopping\n", $response['body']);
        self::assertStringContainsString("Connection: close\r\n", $response['head']);
    }
}
