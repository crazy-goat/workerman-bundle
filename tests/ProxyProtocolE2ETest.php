<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1013
 */
#[Group('e2e')]
final class ProxyProtocolE2ETest extends TestCase
{
    use CleansUpOnSignal;

    private const APP = __DIR__ . '/Fixtures/proxy_protocol_app.php';

    private const V1 = "PROXY TCP4 203.0.113.7 10.0.0.1 51234 80\r\n";

    private const V2_SIGNATURE = "\r\n\r\n\0\r\nQUIT\n";

    private const REQUEST = "GET /whoami HTTP/1.1\r\nHost: localhost\r\n\r\n";

    private string $dir = '';

    private string $address = '';

    private int $connectionTimeout = 2;

    /** @var resource|null */
    private $server;

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->cleanUpOnSignal();
        $this->dir = \sys_get_temp_dir() . '/wmb1013-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->restoreSignalHandlers();
    }

    private function cleanUp(): void
    {
        $this->stopServer();
        if ($this->dir !== '' && \is_dir($this->dir)) {
            \exec('rm -rf ' . \escapeshellarg($this->dir));
        }
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function headers(): iterable
    {
        yield 'v1 TCP4' => [self::V1, '203.0.113.7', 51234];
        yield 'v1 TCP6' => ["PROXY TCP6 2001:DB8:0:0:0:0:0:7 ::1 65535 80\r\n", '2001:db8::7', 65535];
        yield 'v1 TCP6 with a mapped IPv4 client' => ["PROXY TCP6 ::ffff:203.0.113.9 ::1 5000 80\r\n", '203.0.113.9', 5000];
        yield 'v2 IPv4' => [self::v2(0x21, 0x11, \inet_pton('203.0.113.8') . \inet_pton('10.0.0.1') . \pack('nn', 4000, 80)), '203.0.113.8', 4000];
        yield 'v2 IPv6 with a TLV' => [self::v2(0x21, 0x21, \inet_pton('2001:db8::8') . \inet_pton('::1') . \pack('nn', 4001, 80) . "\x04\x00\x01x"), '2001:db8::8', 4001];
    }

    #[DataProvider('headers')]
    public function testTheApplicationSeesTheClientAddressOnEveryRequest(string $header, string $address, int $port): void
    {
        $this->start();

        $client = $this->connect();
        $this->write($client, $header . self::REQUEST);
        $first = $this->whoami($client);
        $this->write($client, self::REQUEST);

        self::assertSame($address, $first['address']);
        self::assertSame($port, $first['port']);
        self::assertStringStartsWith('127.0.0.1:', (string) $first['peer']);
        self::assertSame($first, $this->whoami($client));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function headersWithoutAClientAddress(): iterable
    {
        yield 'v1 UNKNOWN' => ["PROXY UNKNOWN\r\n"];
        yield 'v2 LOCAL' => [self::v2(0x20, 0x00, '')];
        yield 'v2 UNSPEC' => [self::v2(0x21, 0x00, '')];
    }

    #[DataProvider('headersWithoutAClientAddress')]
    public function testAHeaderWithoutAnAddressKeepsThePeer(string $header): void
    {
        $this->start();

        $client = $this->connect();
        $this->write($client, $header . self::REQUEST);
        $answer = $this->whoami($client);

        self::assertSame('127.0.0.1', $answer['address']);
        self::assertSame('127.0.0.1:' . $answer['port'], $answer['peer']);
    }

    public function testAHeaderInManyPacketsAndPipelinedRequests(): void
    {
        $this->start();

        foreach ([self::V1, self::v2(0x21, 0x11, "\xCB\0\x71\x07\x0A\0\0\x01\xC8\x22\0\x50")] as $header) {
            $client = $this->connect();
            foreach (\str_split($header . 'GET /who') as $byte) {
                $this->write($client, $byte);
                \usleep(2_000);
            }
            $this->write($client, "ami HTTP/1.1\r\nHost: localhost\r\n\r\n" . self::REQUEST);

            $response = $this->readUntil($client, '/(\{[^}]*\}.*){2}/s');
            self::assertSame(2, \substr_count($response, '"address":"203.0.113.7"'));
            \fclose($client);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'no header' => [self::REQUEST];
        yield 'two spaces' => ["PROXY TCP4  203.0.113.7 10.0.0.1 1 80\r\n" . self::REQUEST];
        yield 'no CR' => ["PROXY TCP4 203.0.113.7 10.0.0.1 1 80\n" . self::REQUEST . \str_repeat('a', 100)];
        yield 'endless v1' => ['PROXY TCP4 ' . \str_repeat('1', 200)];
        yield 'too long v2' => [self::V2_SIGNATURE . "\x21\x11\xFF\xFF"];
        yield 'short v2' => [self::v2(0x21, 0x11, 'abc') . self::REQUEST];
        yield 'TLS handshake' => ["\x16\x03\x01\x02\x00"];
    }

    #[DataProvider('refused')]
    public function testABadOrMissingHeaderClosesWithoutAnAnswer(string $bytes): void
    {
        $this->start();

        $client = $this->connect();
        $this->write($client, $bytes);

        self::assertSame('', $this->readToTheEnd($client, 1.5));
    }

    public function testARequestThatTheWorkerHasCachedStillNeedsAHeader(): void
    {
        $this->start();
        $client = $this->connect();
        $this->write($client, self::V1);
        \usleep(50_000);
        $this->write($client, self::REQUEST);
        $this->whoami($client);

        $second = $this->connect();
        $this->write($second, self::REQUEST);

        self::assertSame('', $this->readToTheEnd($second, 1.5));
    }

    public function testASecondHeaderIsBadHttp(): void
    {
        $this->start();
        $client = $this->connect();
        $this->write($client, self::V1 . self::REQUEST);
        $this->whoami($client);
        $this->write($client, "PROXY TCP4 198.51.100.1 10.0.0.1 1 80\r\n" . self::REQUEST);

        self::assertStringStartsWith('HTTP/1.1 400 ', $this->readToTheEnd($client, 5.0));
    }

    public function testAnUntrustedPeerIsClosedAtOnceAndLoggedOnce(): void
    {
        $this->start(trusted: '10.0.0.0/8,::1');

        for ($i = 0; $i < 5; ++$i) {
            $client = $this->connect();
            $this->write($client, self::V1 . self::REQUEST);
            self::assertSame('', $this->readToTheEnd($client, 1.0));
        }

        $log = (string) \file_get_contents($this->dir . '/workerman.log');
        self::assertSame(1, \substr_count($log, 'the peer is not in "trusted_sources"'), $log);
        self::assertStringNotContainsString('203.0.113.7', $log);
    }

    public function testAnIncompleteHeaderEndsAtTheConnectionTimeoutAndAnEarlyCloseIsHarmless(): void
    {
        $this->start();
        $early = $this->connect();
        $this->write($early, 'PROXY TCP4 ');
        \fclose($early);

        $silent = $this->connect();
        $partial = $this->connect();
        $this->write($partial, 'PROXY ');
        $headerOnly = $this->connect();
        $this->write($headerOnly, self::V1);

        foreach ([$silent, $partial, $headerOnly] as $client) {
            self::assertSame('', $this->readToTheEnd($client, 6.0));
        }

        $client = $this->connect();
        $this->write($client, self::V1 . self::REQUEST);
        self::assertSame('203.0.113.7', $this->whoami($client)['address']);
    }

    public function testWithoutAConnectionTimeoutAHeaderCanBeFinishedLaterAndTheStartWarns(): void
    {
        $this->connectionTimeout = 0;
        $this->start();
        $client = $this->connect();
        $this->write($client, 'PROXY TCP4 ');
        \sleep(4);
        $this->write($client, "203.0.113.7 10.0.0.1 51234 80\r\n" . self::REQUEST);

        self::assertSame('203.0.113.7', $this->whoami($client)['address']);
        self::assertStringContainsString('with "connection_timeout: 0"', (string) \file_get_contents($this->dir . '/workerman.log'));
    }

    public function testTheConnectionsCommandShowsTheClientAddress(): void
    {
        $this->connectionTimeout = 0;
        $this->start();
        $client = $this->connect();
        $this->write($client, self::V1 . self::REQUEST);
        $this->whoami($client);

        $process = \proc_open(
            [\PHP_BINARY, self::APP, 'connections'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $this->environment('http://' . \substr($this->address, \strlen('tcp://')), '1', '127.0.0.1'),
        );
        self::assertIsResource($process);
        $output = (string) \stream_get_contents($pipes[1]);
        \fclose($pipes[1]);
        \proc_close($process);

        self::assertStringContainsString('203.0.113.7:51234', $output);
        self::assertSame(1, \substr_count((string) \file_get_contents($this->dir . '/workerman.log'), 'with "connection_timeout: 0"'), 'Only the start warns');
    }

    public function testAGracefulStopEndsWhenAHeaderIsUnfinished(): void
    {
        $this->start();
        $client = $this->connect();
        $this->write($client, 'PROXY ');
        \usleep(100_000);
        $server = $this->server;
        self::assertNotNull($server);

        \proc_terminate($server, \SIGQUIT);

        self::assertSame('', $this->readToTheEnd($client, 6.0));
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($server)['running'], 10), 'The server still runs');
    }

    public function testBodiesAndTheConnectionLimitStillWork(): void
    {
        $this->start();

        $client = $this->connect();
        $this->write($client, self::V1 . "POST /whoami HTTP/1.1\r\nHost: localhost\r\nContent-Length: 2000\r\nExpect: 100-continue\r\n\r\n");
        \usleep(50_000);
        $this->write($client, \str_repeat('x', 2000));
        self::assertSame(2000, $this->whoami($client)['length']);
        $this->write($client, "POST /whoami HTTP/1.1\r\nHost: localhost\r\nContent-Length: 5000\r\n\r\n");
        self::assertStringStartsWith('HTTP/1.1 413 ', $this->readToTheEnd($client, 5.0));

        for ($i = 0; $i < 10; ++$i) {
            $refused = $this->connect();
            $this->write($refused, self::REQUEST);
            $this->readToTheEnd($refused, 5.0);
        }
        $client = $this->connect();
        $this->write($client, self::V1 . self::REQUEST);
        self::assertSame('203.0.113.7', $this->whoami($client)['address']);
    }

    public function testADualStackListenerMatchesAnIpv4Range(): void
    {
        if (@\stream_socket_server('tcp://[::1]:0') === false) {
            self::markTestSkipped('IPv6 is not available.');
        }
        $this->start(trusted: '127.0.0.0/8', host: '[::]');

        $client = $this->connect();
        $this->write($client, self::V1 . self::REQUEST);

        self::assertSame('203.0.113.7', $this->whoami($client)['address']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function ipv6Peers(): iterable
    {
        yield 'IPv6 listener, option off' => ['[::1]', '[::1]', '::1'];
        yield 'IPv6 peer of a dual-stack listener' => ['[::]', '[::1]', '::1'];
        yield 'IPv4 peer of a dual-stack listener' => ['[::]', '127.0.0.1', '127.0.0.1'];
    }

    #[DataProvider('ipv6Peers')]
    public function testThePeerAddressHasNoBracketsAndNoMappedForm(string $host, string $peer, string $expected): void
    {
        if (@\stream_socket_server('tcp://[::1]:0') === false) {
            self::markTestSkipped('IPv6 is not available.');
        }
        $this->start(host: $host, enabled: '0');
        $this->address = 'tcp://' . $peer . \substr($this->address, (int) \strrpos($this->address, ':'));

        $client = $this->connect();
        $this->write($client, "GET /ip HTTP/1.1\r\nHost: localhost\r\nX-Forwarded-For: 203.0.113.9\r\n\r\n");
        $answer = $this->ip($client);

        self::assertSame($expected, $answer['address']);
        self::assertSame($expected, $answer['connection']);
        self::assertSame('203.0.113.9', $answer['client']);
        self::assertSame((int) \substr((string) \strrchr((string) \stream_socket_get_name($client, false), ':'), 1), $answer['port']);
    }

    public function testWithTheOptionOffTheHeaderIsABadRequest(): void
    {
        $this->start(enabled: '0');

        $client = $this->connect();
        $this->write($client, self::REQUEST);
        $answer = $this->whoami($client);
        self::assertSame('127.0.0.1', $answer['address']);
        self::assertSame('', (string) $answer['peer']);

        $client = $this->connect();
        $this->write($client, self::V1 . self::REQUEST);
        self::assertStringStartsWith('HTTP/1.1 400 ', $this->readToTheEnd($client, 5.0));
    }

    public function testHttpsStopsTheStart(): void
    {
        $output = ['file', $this->dir . '/server.log', 'a'];
        $server = \proc_open([\PHP_BINARY, self::APP, 'start'], [1 => $output, 2 => $output], $pipes, null, [
            ...$this->environment('https://127.0.0.1:0', '1', '127.0.0.1'),
        ]);
        self::assertIsResource($server);
        $this->server = $server;

        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($server)['running'], 30), 'The server started');
        self::assertStringContainsString('works only with http://', (string) \file_get_contents($this->dir . '/server.log'));
    }

    private static function v2(int $command, int $family, string $payload): string
    {
        return self::V2_SIGNATURE . \chr($command) . \chr($family) . \pack('n', \strlen($payload)) . $payload;
    }

    private function start(string $trusted = '127.0.0.1', string $host = '127.0.0.1', string $enabled = '1'): void
    {
        $probe = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($probe);
        $port = (int) \substr((string) \strrchr((string) \stream_socket_get_name($probe, false), ':'), 1);
        \fclose($probe);
        $this->address = 'tcp://' . ($host === '[::]' ? '127.0.0.1' : $host) . ':' . $port;

        $output = ['file', $this->dir . '/server.log', 'a'];
        $server = \proc_open(
            [\PHP_BINARY, self::APP, 'start'],
            [1 => $output, 2 => $output],
            $pipes,
            null,
            $this->environment('http://' . $host . ':' . $port, $enabled, $trusted),
        );
        self::assertIsResource($server);
        $this->server = $server;

        self::assertTrue(
            Wait::until(fn(): bool => \str_contains((string) @\file_get_contents($this->dir . '/workerman.log'), '"behind-lb" started'), 30),
            'No start: ' . \file_get_contents($this->dir . '/server.log'),
        );
        self::assertTrue(Wait::until(function (): bool {
            $client = @\stream_socket_client($this->address, $code, $error, 0.2);

            return $client !== false && \fclose($client);
        }, 10));
    }

    /**
     * @return array<string, string>
     */
    private function environment(string $listen, string $enabled, string $trusted): array
    {
        return [
            ...\getenv(),
            'APP_CACHE_DIR' => $this->dir . '/cache',
            'WMB_PROXY_DIR' => $this->dir,
            'WMB_PROXY_LISTEN' => $listen,
            'WMB_PROXY_ENABLED' => $enabled,
            'WMB_PROXY_TRUSTED' => $trusted,
            'WMB_PROXY_CONNECTION_TIMEOUT' => (string) $this->connectionTimeout,
        ];
    }

    private function stopServer(): void
    {
        $server = $this->server;
        if ($server === null) {
            return;
        }
        $this->server = null;

        \proc_terminate($server, \SIGQUIT);
        if (!Wait::until(static fn(): bool => !\proc_get_status($server)['running'], 10)) {
            \proc_terminate($server, \SIGKILL);
        }
        \proc_close($server);
    }

    /**
     * @return resource
     */
    private function connect()
    {
        $client = \stream_socket_client($this->address, $code, $error, 5.0);
        self::assertIsResource($client);

        return $client;
    }

    /**
     * @param resource $client
     */
    private function write($client, string $bytes): void
    {
        @\fwrite($client, $bytes);
    }

    /**
     * @param resource $client
     * @return array{address: string, port: int, connection: string, client: string}
     */
    private function ip($client): array
    {
        \preg_match('/\{[^}]*\}/', $this->readUntil($client, '/\{[^}]*\}/'), $matches);

        /** @var array{address: string, port: int, connection: string, client: string} */
        return \json_decode($matches[0] ?? '', true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param resource $client
     * @return array{address: string, port: int, peer: ?string, length: int}
     */
    private function whoami($client): array
    {
        $response = $this->readUntil($client, '/\{[^}]*\}/');
        \preg_match('/\{[^}]*\}/', $response, $matches);
        /** @var array{address: string, port: int, peer: ?string, length: int} */
        return \json_decode($matches[0] ?? '', true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param resource $client
     */
    private function readUntil($client, string $pattern): string
    {
        $response = '';
        $deadline = \microtime(true) + 15;
        \stream_set_timeout($client, 0, 100_000);
        while (\preg_match($pattern, $response) !== 1) {
            self::assertLessThan($deadline, \microtime(true), 'No response: ' . \substr($response, 0, 500));
            $chunk = (string) @\fread($client, 8192);
            self::assertFalse($chunk === '' && \feof($client), 'The server closed the connection: ' . $response);
            $response .= $chunk;
        }

        return $response;
    }

    /**
     * @param resource $client
     */
    private function readToTheEnd($client, float $within): string
    {
        $response = '';
        $deadline = \microtime(true) + $within;
        \stream_set_timeout($client, 0, 100_000);
        while (!\feof($client)) {
            self::assertLessThan($deadline, \microtime(true), 'The connection is still open');
            $response .= (string) @\fread($client, 8192);
        }

        return $response;
    }
}
