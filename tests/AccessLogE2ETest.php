<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\DependencyInjection\ConfigurationTreeBuilder;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Loader\DefinitionFileLoader;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/924
 */
#[Group('e2e')]
final class AccessLogE2ETest extends TestCase
{
    use CleansUpOnSignal;
    use RunsProbeServer;

    private const LINE = '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d (\S+) "(\S+) (\S+)" (\d{3}) (\d+) \d+\.\d{3}$/';

    public function testEachRequestGivesOneLineWithoutTheQueryStringAndTheHeaders(): void
    {
        $this->startWithLog();
        $client = $this->connect();

        $app = $this->request('GET', '/app?token=secret', "Authorization: Bearer secret\r\n", $client);
        $this->request('POST', '/app', "Content-Length: 0\r\n", $client);
        $this->request('GET', '/nothing', client: $client);

        $lines = $this->lines(3);
        self::assertSame(['127.0.0.1', 'GET', '/app', '200', (string) \strlen($app['body'])], $lines[0]);
        self::assertSame(['POST', '/app', '200'], \array_slice($lines[1], 1, 3));
        self::assertSame(['GET', '/nothing', '404'], \array_slice($lines[2], 1, 3));
        self::assertStringNotContainsString('secret', (string) \file_get_contents($this->dir . '/access.log'));
        self::assertSame(0, \fileperms($this->dir . '/access.log') & 0027);
    }

    public function testControlBytesAndQuotesInThePathAreEscaped(): void
    {
        $this->startWithLog();

        $this->request('GET', "/a\"b\\c\x9b\xc2\x85d");

        self::assertSame('/a\x22b\x5Cc\x9B\xC2\x85d', $this->lines(1)[0][2]);
    }

    public function testALongPathIsCut(): void
    {
        $this->startWithLog();

        $this->request('GET', '/' . \str_repeat('a', 3000));

        self::assertSame(2048, \strlen($this->lines(1)[0][2]));
    }

    public function testTheStatusAndTheBodyBytesOfOtherResponses(): void
    {
        \file_put_contents($this->dir . '/public/small.txt', \str_repeat('a', 100));
        \file_put_contents($this->dir . '/public/big.bin', \str_repeat('b', 3 * 1024 * 1024));
        $this->startWithLog();
        $client = $this->connect();

        $this->request('HEAD', '/small.txt', client: $client);
        $file = $this->request('GET', '/small.txt', client: $client);
        \preg_match('/^ETag: (.+)\r$/mi', $file['head'], $etag);
        self::assertTrue(isset($etag[1]));
        $this->request('GET', '/small.txt', "If-None-Match: {$etag[1]}\r\n", $client);
        self::assertSame(3 * 1024 * 1024, \strlen($this->request('GET', '/file', client: $client)['body']));
        $this->request('HEAD', '/file', client: $client);
        \fwrite($client, "GET /stream HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $stream = '';
        while (!\str_ends_with($stream, "0\r\n\r\n")) {
            $chunk = \fread($client, 8192);
            self::assertNotEmpty($chunk);
            $stream .= $chunk;
        }
        $this->request('HEAD', '/stream', client: $client);
        $this->request('GET', '/fail', client: $client);

        $results = \array_map(static fn(array $line): array => \array_slice($line, 1), $this->lines(8));
        self::assertSame(['HEAD', '/small.txt', '200', '0'], $results[0]);
        self::assertSame(['GET', '/small.txt', '200', '100'], $results[1]);
        self::assertSame(['GET', '/small.txt', '304', '0'], $results[2]);
        self::assertSame(['GET', '/file', '200', (string) (3 * 1024 * 1024)], $results[3]);
        self::assertSame(['HEAD', '/file', '200', '0'], $results[4]);
        self::assertSame(['GET', '/stream', '200', '13'], $results[5]);
        self::assertSame(['HEAD', '/stream', '200', '0'], $results[6]);
        self::assertSame(['GET', '/fail', '500'], \array_slice($results[7], 0, 3));
    }

    public function testPipelinedRequestsAndAClientThatGoesAway(): void
    {
        \file_put_contents($this->dir . '/public/big.bin', \str_repeat('b', 3 * 1024 * 1024));
        $this->startWithLog();

        $client = $this->connect();
        \fwrite($client, \str_repeat("GET /app HTTP/1.1\r\nHost: localhost\r\n\r\n", 2));
        $this->lines(2);

        $gone = $this->connect();
        \fwrite($gone, "GET /file HTTP/1.1\r\nHost: localhost\r\n\r\n");
        \fclose($gone);

        self::assertSame(['GET', '/file', '200'], \array_slice($this->lines(3)[2], 1, 3));
    }

    public function testTheClientAddressComesFromATrustedProxyOnly(): void
    {
        $this->startWithLog(['WMB_PROBE_TRUSTED' => '127.0.0.1']);

        $response = $this->request('GET', '/app', "X-Forwarded-For: 203.0.113.9\r\n");

        self::assertStringEndsWith(' 203.0.113.9', $response['body']);
        self::assertSame('203.0.113.9', $this->lines(1)[0][0]);
    }

    public function testTheForwardedHeaderOfAnUntrustedClientIsNotUsed(): void
    {
        $this->startWithLog(['WMB_PROBE_TRUSTED' => '10.0.0.1']);

        $this->request('GET', '/app', "X-Forwarded-For: 203.0.113.9\r\n");

        self::assertSame('127.0.0.1', $this->lines(1)[0][0]);
    }

    public function testAUnixSocketHasTheAddressThatTheApplicationSees(): void
    {
        $this->startWithLog(unixSocket: true);

        $response = $this->request('GET', '/app');

        self::assertStringEndsWith(' ' . $this->lines(1)[0][0], $response['body']);
    }

    public function testHealthChecksAreLoggedAndCanBeLeftOut(): void
    {
        $this->startWithLog();
        $this->request('GET', '/_health?x=1');
        self::assertSame(['127.0.0.1', 'GET', '/_health', '200', '3'], $this->lines(1)[0]);
        $this->stopServer();
        \unlink($this->dir . '/access.log');
        \unlink($this->dir . '/workerman.log');

        $this->startWithLog(['WMB_PROBE_LOG_HEALTH' => '0']);
        $this->request('GET', '/_health');
        $this->request('GET', '/app');

        self::assertSame('/app', $this->lines(1)[0][2]);
    }

    public function testItCanWriteToTheOutputOfAServerInTheForeground(): void
    {
        $this->start(['WMB_PROBE_ACCESS_LOG' => 'php://stdout']);

        $this->request('GET', '/app');

        self::assertTrue(Wait::until(fn(): bool => \str_contains((string) \file_get_contents($this->dir . '/server.log'), ' "GET /app" 200 '), 10));
    }

    public function testAStringIsTheShortFormOfThePath(): void
    {
        self::assertSame(['path' => '/a.log', 'health_checks' => true], $this->config(['access_log' => '/a.log'])['access_log']);
        self::assertArrayNotHasKey('access_log', $this->config([]));
    }

    public function testFalseTurnsItOff(): void
    {
        self::assertNull($this->config(['access_log' => false])['access_log']['path']);
    }

    public function testItIsOffByDefault(): void
    {
        $this->start();
        $this->request('GET', '/app');

        self::assertFileDoesNotExist($this->dir . '/access.log');
    }

    public function testAFileThatCannotBeWrittenIsReportedOnce(): void
    {
        \mkdir($this->dir . '/access.log');
        $this->startWithLog();

        $this->request('GET', '/app');
        self::assertStringStartsWith('app ', $this->request('GET', '/app')['body']);

        self::assertSame(1, \substr_count((string) \file_get_contents($this->dir . '/workerman.log'), 'cannot write its access log'));
    }

    /**
     * @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    private function config(array $server): array
    {
        $tree = new TreeBuilder('workerman');
        $loader = new DefinitionFileLoader($tree, new FileLocator(__DIR__));
        (new ConfigurationTreeBuilder())->configure(new DefinitionConfigurator($tree, $loader, __DIR__, __FILE__));

        return (new Processor())->process($tree->buildTree(), [['servers' => [['name' => 's', ...$server]]]])['servers'][0];
    }

    /**
     * @param array<string, string> $environment
     */
    private function startWithLog(array $environment = [], bool $unixSocket = false): void
    {
        $this->start(['WMB_PROBE_ACCESS_LOG' => $this->dir . '/access.log', ...$environment], $unixSocket);
    }

    /**
     * @return list<list<string>>
     */
    private function lines(int $count): array
    {
        $read = fn(): array => \file($this->dir . '/access.log', \FILE_IGNORE_NEW_LINES) ?: [];
        Wait::until(fn(): bool => \is_file($this->dir . '/access.log') && \count($read()) >= $count, 10);
        $lines = $read();
        self::assertCount($count, $lines, \implode("\n", $lines));

        return \array_map(static function (string $line): array {
            self::assertSame(1, \preg_match(self::LINE, $line, $matches), $line);

            return \array_slice($matches, 1);
        }, $lines);
    }
}
