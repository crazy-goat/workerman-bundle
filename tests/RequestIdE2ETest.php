<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1312
 */
#[Group('e2e')]
final class RequestIdE2ETest extends TestCase
{
    use CleansUpOnSignal;
    use RunsProbeServer;

    public function testARequestWithoutTheHeaderGetsANewIdEverywhere(): void
    {
        $this->startWithRequestId();
        $client = $this->connect();

        $first = $this->request('GET', '/request-id', client: $client);
        $second = $this->request('GET', '/request-id', client: $client);

        $id = $this->id($first);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $id);
        self::assertNotSame($id, $this->id($second));
        self::assertSame(['attribute' => $id, 'header' => $id, 'server' => $id, 'log' => $id], \json_decode($first['body'], true));
        self::assertSame([$id, $this->id($second)], $this->loggedIds(2));
    }

    public function testTheHeaderOfAnUntrustedClientIsReplaced(): void
    {
        $this->startWithRequestId();

        $response = $this->request('GET', '/request-id', "X-Request-Id: chosen-by-client\r\n");
        $twice = $this->request('GET', '/request-id', "X-Request-Id: one\r\nX-Request-Id: two\r\n");

        foreach ([$response, $twice] as $answer) {
            $id = $this->id($answer);
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $id);
            self::assertSame(['attribute' => $id, 'header' => $id, 'server' => $id, 'log' => $id], \json_decode($answer['body'], true));
        }
    }

    public function testTheHeaderOfATrustedProxyIsKeptIfItIsSafe(): void
    {
        $this->startWithRequestId(['WMB_PROBE_TRUSTED' => '127.0.0.1']);

        $kept = $this->request('GET', '/request-id', "X-Request-Id: edge-42\r\n");
        $unsafe = $this->request('GET', '/request-id', "X-Request-Id: a\" 200 0\r\n");

        self::assertSame('edge-42', $this->id($kept));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $this->id($unsafe));
        self::assertSame(['edge-42', $this->id($unsafe)], $this->loggedIds(2));
    }

    public function testAUnixSocketCountsAsTheLocalAddress(): void
    {
        $this->start(['WMB_PROBE_REQUEST_ID' => '1', 'WMB_PROBE_TRUSTED' => '127.0.0.1'], true);

        $response = $this->request('GET', '/request-id', "X-Request-Id: from-socket\r\n");

        self::assertSame('from-socket', $this->id($response));
    }

    public function testResponsesThatDoNotComeFromAControllerHaveTheId(): void
    {
        \file_put_contents($this->dir . '/public/small.txt', 'a');
        $this->startWithRequestId();

        $ids = [];
        foreach (['/_health', '/small.txt', '/nothing', '/file', '/fail'] as $path) {
            $ids[] = $this->id($this->request('GET', $path));
        }
        $client = $this->connect();
        \fwrite($client, "GET /stream HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $stream = '';
        while (!\str_ends_with($stream, "0\r\n\r\n")) {
            $chunk = \fread($client, 8192);
            self::assertNotEmpty($chunk);
            $stream .= $chunk;
        }
        $ids[] = $this->id(['head' => \strstr($stream, "\r\n\r\n", true) . "\r\n"]);

        self::assertSame($ids, \array_values(\array_unique($ids)));
        self::assertSame($ids, $this->loggedIds(6));
    }

    public function testNothingChangesWithoutTheOption(): void
    {
        $this->start(['WMB_PROBE_ACCESS_LOG' => $this->dir . '/access.log']);

        $response = $this->request('GET', '/app', "X-Request-Id: mine\r\n");

        self::assertStringNotContainsStringIgnoringCase('X-Request-Id', $response['head']);
        self::assertMatchesRegularExpression('~ "GET /app" 200 \d+ \d+\.\d{3}\n$~', $this->log(1));
    }

    /**
     * @param array<string, string> $environment
     */
    private function startWithRequestId(array $environment = []): void
    {
        $this->start(['WMB_PROBE_REQUEST_ID' => '1', 'WMB_PROBE_ACCESS_LOG' => $this->dir . '/access.log', ...$environment]);
    }

    /**
     * @param array{head: string} $response
     */
    private function id(array $response): string
    {
        self::assertSame(1, \preg_match_all('/^X-Request-Id: (.*)\r$/mi', $response['head'], $matches), $response['head']);

        return $matches[1][0];
    }

    private function log(int $lines): string
    {
        $log = '';
        self::assertTrue(Wait::until(function () use (&$log, $lines): bool {
            $log = (string) @\file_get_contents($this->dir . '/access.log');

            return \substr_count($log, "\n") >= $lines;
        }, 10), $log);

        return $log;
    }

    /**
     * @return list<string>
     */
    private function loggedIds(int $lines): array
    {
        return \array_map(
            static fn(string $line): string => \substr((string) \strrchr($line, ' '), 1),
            \explode("\n", \trim($this->log($lines))),
        );
    }
}
