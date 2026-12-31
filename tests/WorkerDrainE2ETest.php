<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Test\Fixtures\WorkerDrainKernel;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1267
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1322
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1344
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1345
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1358
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1360
 */
#[Group('e2e')]
final class WorkerDrainE2ETest extends TestCase
{
    private const APP = __DIR__ . '/Fixtures/worker_drain_app.php';

    private const END_WITHIN = 10;

    private const QUEUED = 5;

    private string $dir = '';

    private string $address = '';

    private int $workerPid = 0;

    /** @var resource|null */
    private $server;

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->dir = \sys_get_temp_dir() . '/wmb1267-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            \touch($this->dir . '/release');
            $server = $this->server;
            \proc_terminate($server, \SIGINT);
            if (!Wait::until(static fn(): bool => !\proc_get_status($server)['running'], 20)) {
                \proc_terminate($server, \SIGKILL);
            }
            \proc_close($server);
            $this->server = null;
        }

        if ($this->dir !== '') {
            \exec('rm -rf ' . \escapeshellarg($this->dir));
        }
    }

    public function testGracefulStopClosesAnIdleKeepAliveConnection(): void
    {
        $this->start();
        $idle = $this->keptAlive();

        $start = \microtime(true);
        $this->command('stop -g');

        $this->assertClosed($idle);
        $this->assertStopped($start);
    }

    public function testGracefulReloadClosesAnIdleKeepAliveConnection(): void
    {
        $this->start();
        $idle = $this->keptAlive();
        $pid = $this->newPid();

        $start = \microtime(true);
        $this->command('reload -g');

        $this->assertClosed($idle);
        self::assertTrue(Wait::until(fn(): bool => !\in_array($this->newPid(), [0, $pid], true), self::END_WITHIN), 'No new worker answers');
        self::assertLessThan(self::END_WITHIN, \microtime(true) - $start);
        $this->assertNoKill();
    }

    #[TestWith(['stop'])]
    #[TestWith(['reload'])]
    public function testABusyClientDoesNotHoldTheWorker(string $command): void
    {
        $this->start();
        $client = $this->keptAlive();

        $start = \microtime(true);
        $this->command($command . ' -g');

        $response = '';
        $deadline = $start + self::END_WITHIN;
        do {
            self::assertLessThan($deadline, \microtime(true), 'The worker still keeps the busy client');
            $this->request($client, '/pid');
            $response = $this->readResponse($client);
        } while (!\str_contains($response, 'Connection: close'));

        $this->assertClosed($client);
        if ($command === 'stop') {
            $this->assertStopped($start);
        }
    }

    public function testGracefulStopLetsUploadDownloadAndNewConnectionFinish(): void
    {
        $this->start();
        $witness = $this->keptAlive();
        $download = $this->connect();
        $this->request($download, '/file');
        $received = (string) \fread($download, 8192);
        $upload = $this->connect();
        \fwrite($upload, "POST /body HTTP/1.1\r\nHost: localhost\r\nContent-Length: 10\r\n\r\n12345");
        $unused = $this->connect();
        $this->readResponseOf($this->keptAlive());

        $start = \microtime(true);
        $this->command('stop -g');
        $this->assertClosed($witness);

        $this->request($unused, '/pid');
        self::assertStringContainsString('Connection: close', $this->readResponse($unused));
        \fwrite($upload, '67890');
        $response = $this->readResponse($upload);
        self::assertStringContainsString('Connection: close', $response);
        self::assertStringEndsWith("\r\n\r\n10", $response);
        $received .= $this->readToEnd($download);
        self::assertSame(WorkerDrainKernel::DOWNLOAD_BYTES, \strlen(\substr($received, (int) \strpos($received, "\r\n\r\n") + 4)));
        $this->assertStopped($start);
    }

    public function testGracefulStopLetsATlsHandshakeFinish(): void
    {
        TlsTestCertificates::create($this->dir, 'secret');
        $this->start(scheme: 'https');
        $client = $this->connect();
        \stream_set_blocking($client, false);
        self::assertSame(0, \stream_socket_enable_crypto($client, true, \STREAM_CRYPTO_METHOD_TLS_CLIENT));
        $unused = $this->connect();
        self::assertTrue(\stream_socket_enable_crypto($unused, true, \STREAM_CRYPTO_METHOD_TLS_CLIENT));

        $start = \microtime(true);
        $this->command('stop -g');
        $this->assertClosed($unused);

        $handshake = 0;
        Wait::until(static function () use ($client, &$handshake): bool {
            $handshake = \stream_socket_enable_crypto($client, true, \STREAM_CRYPTO_METHOD_TLS_CLIENT);

            return $handshake !== 0;
        }, self::END_WITHIN);
        self::assertTrue($handshake);
        \stream_set_blocking($client, true);
        $this->request($client, '/pid');
        self::assertStringContainsString('Connection: close', $this->readResponse($client));
        $this->assertStopped($start);
    }

    public function testGracefulStopDoesNotAnswerAPipelinedRequestAfterTheClose(): void
    {
        $this->start();
        $client = $this->connect();
        \fwrite($client, "GET /pid HTTP/1.1\r\n");
        $witness = $this->keptAlive();

        $start = \microtime(true);
        $this->command('stop -g');
        $this->assertClosed($witness);
        \fwrite($client, "Host: localhost\r\n\r\n");
        $this->request($client, '/pid');

        $response = $this->readToEnd($client);
        self::assertSame(1, \substr_count($response, 'HTTP/1.1 200 OK'), $response);
        self::assertStringContainsString('Connection: close', $response);
        $this->assertStopped($start);
    }

    #[TestWith(['/slow', '/\r\n\r\n\d+$/'])]
    #[TestWith(['/stream', '/first .*last\r\n0\r\n\r\n$/s'])]
    public function testGracefulStopLetsARunningResponseFinish(string $path, string $expected): void
    {
        $this->start();
        $client = $this->connect();
        $this->request($client, $path);
        $this->waitForRunningRequest();

        $start = \microtime(true);
        $this->command('stop -g');
        \touch($this->dir . '/release');

        self::assertMatchesRegularExpression($expected, $this->readToEnd($client));
        $this->assertStopped($start);
    }

    #[TestWith(['reload'])]
    #[TestWith(['reload -g'])]
    #[TestWith(['', 2])]
    public function testQueuedConnectionsAreAnsweredAtAReloadWithReusePort(string $command, int $maxRequests = 0): void
    {
        if (\PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Only Linux gives each worker its own listen queue.');
        }

        $this->start(reusePort: true, maxRequests: $maxRequests);
        $idle = $this->keptAlive();
        $slow = $this->connect();
        $this->request($slow, '/slow');
        $this->waitForRunningRequest();

        $queued = [];
        for ($i = 0; $i < self::QUEUED; ++$i) {
            $queued[] = $client = $this->connect();
            $this->request($client, '/pid');
        }
        if ($command !== '') {
            $this->command($command);
            self::assertTrue(Wait::until(fn(): bool => \str_contains($this->log(), 'reloading'), self::END_WITHIN));
        }
        \touch($this->dir . '/release');

        $old = $this->pidIn($this->readResponse($slow));
        foreach ($queued as $client) {
            $response = $this->readResponse($client);
            self::assertStringContainsString('200 OK', $response);
            self::assertStringContainsString('Connection: close', $response);
            self::assertSame($old, $this->pidIn($response));
        }
        $this->assertClosed($idle);
        self::assertTrue(Wait::until(fn(): bool => !\in_array($this->newPid(), [0, $old], true), self::END_WITHIN), 'No new worker answers');
        $this->assertNoKill();
    }

    #[TestWith([\SIGINT])]
    #[TestWith([\SIGUSR1])]
    public function testAPlainStopOrReloadAnswersTheRequestThatIsNotReadYet(int $signal): void
    {
        $this->start();
        $clients = [];
        for ($i = 0; $i < self::QUEUED; ++$i) {
            $clients[] = $this->keptAlive();
        }
        $idle = $this->keptAlive();
        $slow = $this->connect();
        $this->request($slow, '/slow');
        $this->waitForRunningRequest();
        foreach ($clients as $client) {
            $this->request($client, '/pid');
        }

        $old = $this->signalWorker($signal);
        \touch($this->dir . '/release');

        self::assertSame($old, $this->pidIn($this->readResponse($slow)));
        foreach ($clients as $client) {
            $response = $this->readResponse($client);
            self::assertStringContainsString('Connection: close', $response);
            self::assertSame($old, $this->pidIn($response));
        }
        $this->assertClosed($idle);
        $this->assertReplaced($old);
    }

    #[TestWith([\SIGINT])]
    #[TestWith([\SIGUSR1])]
    public function testAPlainStopOrReloadOfTheWorkerFinishesARunningDownload(int $signal): void
    {
        $this->start();
        $idle = $this->keptAlive();
        [$download, $received] = $this->startDownload();

        $old = $this->signalWorker($signal);
        $this->assertClosed($idle);
        \posix_kill($old, $signal);

        $this->assertDownloaded($received . $this->readToEnd($download));
        $this->assertReplaced($old);
    }

    #[TestWith(['stop'])]
    #[TestWith(['reload'])]
    public function testAPlainStopOrReloadCommandFinishesARunningDownload(string $command): void
    {
        $this->start();
        $idle = $this->keptAlive();
        [$download, $received] = $this->startDownload();

        $this->command($command);
        $this->assertClosed($idle);

        $this->assertDownloaded($received . $this->readToEnd($download));
        $this->assertNoKill();
    }

    public function testAReloadByAStrategyFinishesADownloadOfAnotherClient(): void
    {
        $this->start(maxRequests: 3);
        $idle = $this->keptAlive();
        [$download, $received] = $this->startDownload();

        $last = $this->connect();
        $this->request($last, '/pid');
        $old = $this->pidIn($this->readResponse($last));
        $this->assertClosed($idle);

        $this->assertDownloaded($received . $this->readToEnd($download));
        $this->assertReplaced($old);
    }

    public function testAnOverrunOfMaxExecutionTimeFinishesADownloadOfAnotherClient(): void
    {
        $this->start(maxExecutionTime: 1);
        $idle = $this->keptAlive();
        [$download, $received] = $this->startDownload();

        $overrun = $this->connect();
        $this->request($overrun, '/overrun');
        $old = $this->pidIn($this->readResponse($overrun));
        $this->assertClosed($idle);

        $this->assertDownloaded($received . $this->readToEnd($download));
        $this->assertReplaced($old);
    }

    public function testTheAlarmOfMaxExecutionTimeCutsADownloadOfAnotherClient(): void
    {
        $this->start(maxExecutionTime: 1);
        $this->keptAlive();
        $old = $this->workerPid;
        [$download, $received] = $this->startDownload();

        $slow = $this->connect();
        $this->request($slow, '/slow');

        self::assertStringContainsString('503', $this->readToEnd($slow));
        self::assertTrue(Wait::until(static fn(): bool => !\posix_kill($old, 0), self::END_WITHIN));
        self::assertLessThan(WorkerDrainKernel::DOWNLOAD_BYTES, \strlen($received . $this->readToEnd($download)));
    }

    public function testAClientThatDoesNotReadHoldsTheWorkerNoLongerThanTheStopTimeout(): void
    {
        $this->start(stopTimeout: 2);
        $this->keptAlive();
        [$download] = $this->startDownload();

        $old = $this->signalWorker(\SIGUSR1);

        $this->assertReplaced($old);
        $this->assertNoKill();
        \fclose($download);
    }

    public function testTooMuchPipelinedInputDoesNotCutARunningDownload(): void
    {
        $this->start(maxPackage: 1000);
        $download = $this->connect();
        \fwrite($download, "GET /file HTTP/1.1\r\nHost: localhost\r\n\r\n" . \str_repeat('x', 4000));
        $this->keptAlive();

        $this->assertDownloaded($this->readToEnd($download));
    }

    #[TestWith(['/pid'])]
    #[TestWith(['/health'])]
    public function testACloseWithUnreadInputIsNotAReset(string $path): void
    {
        $this->start();
        $client = $this->connect();
        \fwrite($client, "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n" . \str_repeat("\r\n", 200_000));

        self::assertStringContainsString('200 OK', $this->readToEnd($client));
        self::assertSame(2, @\fwrite($client, "\r\n"), 'The server reset the connection');
    }

    public function testThe503OfMaxExecutionTimeWithUnreadInputIsNotAReset(): void
    {
        $this->start(maxExecutionTime: 1);
        $client = $this->connect();
        \fwrite($client, "GET /slow HTTP/1.1\r\nHost: localhost\r\n\r\n" . \str_repeat("\r\n", 200_000));

        self::assertStringContainsString('503 Service Unavailable', $this->readToEnd($client));
        self::assertSame(2, @\fwrite($client, "\r\n"), 'The server reset the connection');
    }

    #[TestWith(['/stream'])]
    #[TestWith(['/pid'])]
    public function testACloseOverTlsEndsTheTlsSession(string $path): void
    {
        if (!\extension_loaded('curl')) {
            self::markTestSkipped('The curl extension is required.');
        }

        TlsTestCertificates::create($this->dir, 'secret');
        $this->start(scheme: 'https');
        \touch($this->dir . '/release');
        $curl = \curl_init(\str_replace('tcp://', 'https://', $this->address) . $path);
        \curl_setopt_array($curl, [
            \CURLOPT_HTTP_VERSION => \CURL_HTTP_VERSION_1_0,
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_SSL_VERIFYPEER => false,
            \CURLOPT_SSL_VERIFYHOST => 0,
            \CURLOPT_CONNECTTIMEOUT => self::END_WITHIN,
            \CURLOPT_TIMEOUT => self::END_WITHIN,
        ]);

        self::assertNotFalse(\curl_exec($curl), \curl_error($curl));
    }

    public function testAStopSignalThatArrivesBeforeTheWaitForEventsStopsTheWorker(): void
    {
        $this->start();
        $client = $this->connect();

        $start = \microtime(true);
        $this->request($client, '/gap');
        $old = $this->pidIn($this->readResponse($client));

        self::assertTrue(Wait::until(static fn(): bool => !\posix_kill($old, 0), self::END_WITHIN), 'The worker still runs');
        self::assertLessThan(4, \microtime(true) - $start);
    }

    #[TestWith([\SIGINT])]
    #[TestWith([\SIGUSR1])]
    #[TestWith([\SIGQUIT])]
    #[TestWith([\SIGUSR2])]
    #[TestWith([\SIGQUIT, \SIGINT])]
    public function testTheKernelShutsDownAfterTheLastRequestOfTheDrain(int $signal, int $second = 0): void
    {
        $this->start();
        $queued = $this->keptAlive();
        $slow = $this->connect();
        $this->request($slow, '/slow');
        $this->waitForRunningRequest();
        $this->request($queued, '/pid');

        $old = $this->signalWorker($signal);
        if ($second !== 0) {
            \posix_kill($old, $second);
        }
        \touch($this->dir . '/release');

        $this->readResponse($slow);
        $this->readResponse($queued);
        $this->assertStoppedOnce($old, ['boot', 'request', 'request', 'stopping', 'shutdown']);
    }

    #[Group('alone')]
    public function testTheKernelShutsDownOnceWhenTheDrainReachesItsLimit(): void
    {
        $this->start(stopTimeout: 2);
        $this->keptAlive();
        [$download] = $this->startDownload();

        $old = $this->signalWorker(\SIGUSR1);

        $this->assertStoppedOnce($old, ['boot', 'request', 'stopping', 'shutdown']);
        \fclose($download);
    }

    public function testTheKernelShutsDownOnceWhenThereIsNothingToDrain(): void
    {
        $this->start();
        $this->keptAlive();

        $old = $this->signalWorker(\SIGUSR1);

        $this->assertStoppedOnce($old, ['boot', 'request', 'stopping', 'shutdown']);
    }

    #[Group('alone')]
    public function testAForegroundStopShutsTheKernelDownBeforeTheMasterKillsTheWorker(): void
    {
        $this->start(stopTimeout: 3);
        $this->keptAlive();
        $old = $this->workerPid;
        [$download] = $this->startDownload();

        $this->command('stop');

        $this->assertStoppedOnce($old, ['boot', 'request', 'stopping', 'shutdown']);
        \fclose($download);
    }

    #[TestWith(['http'])]
    #[TestWith(['https'])]
    public function testASilentQueuedConnectionDoesNotHoldTheWorker(string $scheme): void
    {
        if (\PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Only Linux gives each worker its own listen queue.');
        }

        if ($scheme === 'https') {
            TlsTestCertificates::create($this->dir, 'secret');
        }
        $this->start(reusePort: true, scheme: $scheme);
        $slow = $this->connect();
        if ($scheme === 'https') {
            self::assertTrue(\stream_socket_enable_crypto($slow, true, \STREAM_CRYPTO_METHOD_TLS_CLIENT));
        }
        $this->request($slow, '/slow');
        $this->waitForRunningRequest();
        $silent = $this->connect();

        $this->command('reload');
        self::assertTrue(Wait::until(fn(): bool => \str_contains($this->log(), 'reloading'), self::END_WITHIN));
        $start = \microtime(true);
        \touch($this->dir . '/release');
        $old = $this->pidIn($this->readResponse($slow));

        self::assertTrue(Wait::until(static fn(): bool => !\posix_kill($old, 0), self::END_WITHIN));
        self::assertLessThan(5, \microtime(true) - $start);
        \fclose($silent);
    }

    /**
     * @param list<string> $expected
     */
    private function assertStoppedOnce(int $pid, array $expected): void
    {
        self::assertTrue(Wait::until(static fn(): bool => !\posix_kill($pid, 0), self::END_WITHIN), 'The worker still runs');
        $events = [];
        foreach (\file($this->dir . '/lifecycle', \FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            [$event, $of] = \explode(' ', $line);
            if ((int) $of === $pid) {
                $events[] = $event;
            }
        }
        self::assertSame($expected, $events);
    }

    private function signalWorker(int $signal): int
    {
        $client = $this->workerPid;
        self::assertGreaterThan(0, $client);
        self::assertTrue(\posix_kill($client, $signal));

        return $client;
    }

    private function assertReplaced(int $old): void
    {
        self::assertTrue(Wait::until(fn(): bool => !\in_array($this->newPid(), [0, $old], true), self::END_WITHIN), 'No new worker answers');
    }

    /**
     * @return array{resource, string}
     */
    private function startDownload(): array
    {
        $download = $this->connect();
        $this->request($download, '/file');

        return [$download, (string) \fread($download, 8192)];
    }

    private function assertDownloaded(string $received): void
    {
        self::assertSame(WorkerDrainKernel::DOWNLOAD_BYTES, \strlen(\substr($received, (int) \strpos($received, "\r\n\r\n") + 4)));
    }

    private function start(
        bool $reusePort = false,
        int $maxRequests = 0,
        string $scheme = 'http',
        int $stopTimeout = 0,
        int $maxExecutionTime = 0,
        int $maxPackage = 0,
    ): void {
        $probe = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($probe);
        $name = (string) \stream_socket_get_name($probe, false);
        \fclose($probe);
        $this->address = 'tcp://' . $name;
        $context = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]];
        \stream_context_set_default($context);

        $output = ['file', $this->dir . '/server.log', 'a'];
        $server = \proc_open([\PHP_BINARY, self::APP, 'start'], [1 => $output, 2 => $output], $pipes, null, \getenv() + [
            'WMB_DRAIN_DIR' => $this->dir,
            'APP_CACHE_DIR' => $this->dir . '/cache',
            'APP_LOG_DIR' => $this->dir . '/log',
            'WMB_DRAIN_LISTEN' => $scheme . '://' . $name,
            'WMB_DRAIN_REUSE_PORT' => $reusePort ? '1' : '',
            'WMB_DRAIN_MAX_REQUESTS' => (string) $maxRequests,
            'WMB_DRAIN_STOP_TIMEOUT' => (string) $stopTimeout,
            'WMB_DRAIN_MAX_EXECUTION_TIME' => (string) $maxExecutionTime,
            'WMB_DRAIN_MAX_PACKAGE' => (string) $maxPackage,
        ]);
        self::assertIsResource($server);
        $this->server = $server;

        self::assertTrue(Wait::until(fn(): bool => \str_contains($this->log(), '"drain" started') && $this->canConnect(), 30), 'No server: ' . \file_get_contents($this->dir . '/server.log'));
    }

    private function command(string $command): void
    {
        $master = (int) \file_get_contents($this->dir . '/workerman.pid');
        $signal = match ($command) {
            'stop -g' => \SIGQUIT,
            'reload -g' => \SIGUSR2,
            'reload' => \SIGUSR1,
            'stop' => \SIGINT,
            default => self::fail('Unknown command'),
        };
        self::assertTrue(\posix_kill($master, $signal));
    }

    private function canConnect(): bool
    {
        $client = @\stream_socket_client($this->address, $code, $error, 1.0);

        return $client !== false && \fclose($client);
    }

    private function newPid(): int
    {
        $client = @\stream_socket_client($this->address, $code, $error, 1.0);
        if ($client === false) {
            return 0;
        }
        $this->request($client, '/pid');
        \stream_set_timeout($client, 2);
        $pid = $this->pidIn((string) \fread($client, 8192));
        \fclose($client);

        return $pid;
    }

    private function pidIn(string $response): int
    {
        return \preg_match('/\r\n\r\n(\d+)$/', $response, $matches) === 1 ? (int) $matches[1] : 0;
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
     * @return resource
     */
    private function keptAlive()
    {
        $client = $this->connect();
        $this->request($client, '/pid');
        $response = $this->readResponse($client);
        self::assertStringNotContainsString('Connection: close', $response);
        $this->workerPid = $this->pidIn($response);

        return $client;
    }

    /**
     * @param resource $client
     */
    private function readResponseOf($client): void
    {
        $this->request($client, '/pid');
        $this->readResponse($client);
    }

    /**
     * @param resource $client
     */
    private function request($client, string $path): void
    {
        @\fwrite($client, "GET {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n");
    }

    /**
     * @param resource $client
     */
    private function readResponse($client): string
    {
        $response = '';
        $deadline = \microtime(true) + self::END_WITHIN;
        while (!$this->isComplete($response)) {
            self::assertLessThan($deadline, \microtime(true), 'No response: ' . \substr($response, 0, 500));
            $read = [$client];
            $write = $except = null;
            if (\stream_select($read, $write, $except, 0, 50_000) === 1) {
                $chunk = (string) @\fread($client, 8192);
                self::assertFalse($chunk === '' && \feof($client), 'The server closed the connection without a response');
                $response .= $chunk;
            }
        }

        return $response;
    }

    private function isComplete(string $response): bool
    {
        $end = \strpos($response, "\r\n\r\n");

        return $end !== false
            && \preg_match('/^Content-Length: (\d+)/mi', $response, $matches) === 1
            && \strlen($response) >= $end + 4 + (int) $matches[1];
    }

    /**
     * @param resource $client
     */
    private function readToEnd($client): string
    {
        $response = '';
        $deadline = \microtime(true) + self::END_WITHIN;
        while (!\feof($client)) {
            self::assertLessThan($deadline, \microtime(true), 'The connection stays open');
            $read = [$client];
            $write = $except = null;
            if (\stream_select($read, $write, $except, 0, 50_000) === 1) {
                $response .= (string) @\fread($client, 1_048_576);
            }
        }

        return $response;
    }

    /**
     * @param resource $client
     */
    private function assertClosed($client): void
    {
        self::assertSame('', $this->readToEnd($client));
    }

    private function assertStopped(float $start): void
    {
        $server = $this->server;
        self::assertNotNull($server);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($server)['running'], self::END_WITHIN), 'The server still runs');
        self::assertLessThan(self::END_WITHIN, \microtime(true) - $start);
        $this->assertNoKill();
    }

    private function assertNoKill(): void
    {
        self::assertStringNotContainsString('exit with status', $this->log());
    }

    private function waitForRunningRequest(): void
    {
        self::assertTrue(Wait::until(function (): bool {
            \clearstatcache();

            return \is_file($this->dir . '/running');
        }, self::END_WITHIN));
    }

    private function log(): string
    {
        return (string) @\file_get_contents($this->dir . '/workerman.log');
    }
}
