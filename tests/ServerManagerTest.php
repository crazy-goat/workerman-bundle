<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\CacheWarmupTimeoutConfig;
use CrazyGoat\WorkermanBundle\Command\ServerAction;
use CrazyGoat\WorkermanBundle\ConfigLoader;
use CrazyGoat\WorkermanBundle\Exception\ServerAlreadyRunningException;
use CrazyGoat\WorkermanBundle\Exception\ServerNotRunningException;
use CrazyGoat\WorkermanBundle\Exception\ServerStopFailedException;
use CrazyGoat\WorkermanBundle\ProcessInspector;
use CrazyGoat\WorkermanBundle\ServerManager;
use CrazyGoat\WorkermanBundle\StatusFileReader;
use CrazyGoat\WorkermanBundle\Util\Wait;
use CrazyGoat\WorkermanBundle\Worker\RootFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\KernelInterface;
use Workerman\Worker;

final class ServerManagerTest extends TestCase
{
    /**
     * @var list<int>
     */
    private const MANAGED_SIGNALS = [
        \SIGINT,
        \SIGTERM,
        \SIGHUP,
        \SIGTSTP,
        \SIGQUIT,
        \SIGUSR1,
        \SIGUSR2,
        \SIGIOT,
        \SIGIO,
        \SIGPIPE,
    ];

    private string $tmpDir;
    private string $pidFile;
    private string $statusFile;
    private string $connectionsFile;

    private MockObject&KernelInterface $kernel;
    private ConfigLoader $configLoader;
    private ProcessInspector $processInspector;
    private StatusFileReader $statusFileReader;
    private ServerManager $manager;

    private mixed $savedServerTimeout = null;

    private mixed $savedEnvTimeout = null;

    private mixed $savedGetenvTimeout = null;

    private string $savedWorkerCommand = '';

    private bool $savedWorkerDaemonize = false;

    /**
     * @var array<int, callable|int>
     */
    private array $savedSignalHandlers = [];

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/workerman_server_test_' . uniqid();
        mkdir($this->tmpDir, 0700, true);

        $this->pidFile = $this->tmpDir . '/workerman.pid';
        $this->statusFile = $this->tmpDir . '/workerman.status';
        $this->connectionsFile = $this->tmpDir . '/workerman.status.connection';

        $this->kernel = $this->createMock(KernelInterface::class);
        $this->configLoader = new ConfigLoader(
            projectDir: sys_get_temp_dir(),
            cacheDir: sys_get_temp_dir(),
            isDebug: false,
        );
        $this->configLoader->setWorkermanConfig([
            'pid_file' => $this->pidFile,
            'stop_timeout' => 0,
            'graceful_stop_timeout' => 1,
            'status_timeout' => 3,
        ]);
        $this->processInspector = new ProcessInspector();
        $this->statusFileReader = new StatusFileReader($this->configLoader);

        $this->manager = new ServerManager(
            $this->kernel,
            $this->configLoader,
            $this->processInspector,
            $this->statusFileReader,
        );

        CacheWarmupTimeoutConfig::reset();

        $this->savedServerTimeout = $_SERVER[CacheWarmupTimeoutConfig::ENV_VAR] ?? null;
        $this->savedEnvTimeout = $_ENV[CacheWarmupTimeoutConfig::ENV_VAR] ?? null;
        unset($_SERVER[CacheWarmupTimeoutConfig::ENV_VAR], $_ENV[CacheWarmupTimeoutConfig::ENV_VAR]);
        $this->savedGetenvTimeout = getenv(CacheWarmupTimeoutConfig::ENV_VAR);
        putenv(CacheWarmupTimeoutConfig::ENV_VAR);

        $this->savedWorkerCommand = Worker::$command;
        $this->savedWorkerDaemonize = Worker::$daemonize;
        if (\function_exists('pcntl_signal_get_handler')) {
            foreach (self::MANAGED_SIGNALS as $signal) {
                $this->savedSignalHandlers[$signal] = \pcntl_signal_get_handler($signal);
            }
        }
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        CacheWarmupTimeoutConfig::reset();

        if ($this->savedServerTimeout !== null) {
            $_SERVER[CacheWarmupTimeoutConfig::ENV_VAR] = $this->savedServerTimeout;
        } else {
            unset($_SERVER[CacheWarmupTimeoutConfig::ENV_VAR]);
        }
        if ($this->savedEnvTimeout !== null) {
            $_ENV[CacheWarmupTimeoutConfig::ENV_VAR] = $this->savedEnvTimeout;
        } else {
            unset($_ENV[CacheWarmupTimeoutConfig::ENV_VAR]);
        }
        if (is_string($this->savedGetenvTimeout)) {
            putenv(CacheWarmupTimeoutConfig::ENV_VAR . '=' . $this->savedGetenvTimeout);
        } else {
            putenv(CacheWarmupTimeoutConfig::ENV_VAR);
        }

        Worker::$command = $this->savedWorkerCommand;
        Worker::$daemonize = $this->savedWorkerDaemonize;

        foreach ($this->savedSignalHandlers as $signal => $handler) {
            \pcntl_signal($signal, $signal === \SIGPIPE ? \SIG_IGN : $handler);
        }
    }

    public function testCanBeConstructedWithCollaborators(): void
    {
        $manager = new ServerManager(
            $this->kernel,
            $this->configLoader,
            $this->processInspector,
            $this->statusFileReader,
        );

        $this->assertInstanceOf(ServerManager::class, $manager);
    }

    public function testRootGivesANewLogDirectoryToTheWorkerUserBeforeItsOwnWarning(): void
    {
        if (!\function_exists('posix_geteuid') || \posix_geteuid() !== 0 || \posix_getpwnam('nobody') === false) {
            $this->markTestSkipped('Needs root and the user "nobody".');
        }
        chmod($this->tmpDir, 0755);
        $log = $this->tmpDir . '/logs/workerman.log';
        $this->configLoader->setWorkermanConfig(['pid_file' => $this->pidFile, 'log_file' => $log, 'user' => 'nobody']);

        (new \ReflectionMethod($this->manager, 'warnAboutInheritedState'))->invoke($this->manager, 'a test');
        RootFile::configure(null, null);

        clearstatcache();
        $account = \posix_getpwnam('nobody');
        $this->assertNotFalse($account);
        $this->assertSame($account['uid'], fileowner($this->tmpDir . '/logs'));
        $this->assertStringContainsString('a test', (string) file_get_contents($log));
    }

    public function testResolveCacheWarmupTimeoutDefaultsWhenHolderEmpty(): void
    {
        $ref = new \ReflectionMethod($this->manager, 'resolveCacheWarmupTimeout');

        $this->assertSame(CacheWarmupTimeoutConfig::DEFAULT, $ref->invoke($this->manager));
    }

    public function testResolveCacheWarmupTimeoutUsesHolderValue(): void
    {
        CacheWarmupTimeoutConfig::set(77);

        $ref = new \ReflectionMethod($this->manager, 'resolveCacheWarmupTimeout');

        $this->assertSame(77, $ref->invoke($this->manager));
    }

    public function testWriteMasterFingerprintSkipsWithoutPidFile(): void
    {
        $this->configLoader->setWorkermanConfig(['pid_file' => '']);
        $logger = new ServerManagerRecordingLogger();
        $manager = $this->createManagerWithLogger($logger);

        $this->invokeWriteMasterFingerprint($manager, false);

        $this->assertFileDoesNotExist($this->pidFile . '.fingerprint');
        $this->assertCount(1, $logger->records);
        $this->assertSame('info', $logger->records[0]['level']);
        $this->assertStringContainsString('No pid_file configured; skipping master fingerprint', $logger->records[0]['message']);
    }

    public function testWriteMasterFingerprintSkipsInDaemonMode(): void
    {
        $logger = new ServerManagerRecordingLogger();
        $manager = $this->createManagerWithLogger($logger);

        $this->invokeWriteMasterFingerprint($manager, true);

        $this->assertFileDoesNotExist($this->pidFile . '.fingerprint');
        $this->assertCount(1, $logger->records);
        $this->assertSame('info', $logger->records[0]['level']);
        $this->assertStringContainsString('Daemon mode: skipping launcher fingerprint', $logger->records[0]['message']);
    }

    public function testWriteMasterFingerprintWritesSidecarWith0600Permissions(): void
    {
        $logger = new ServerManagerRecordingLogger();
        $manager = $this->createManagerWithLogger($logger);

        $this->invokeWriteMasterFingerprint($manager, false);

        $path = $this->pidFile . '.fingerprint';
        $this->assertFileExists($path);
        $this->assertMatchesRegularExpression('/^\d+\|\d+\|\d+$/', (string) file_get_contents($path));
        $this->assertSame([], $logger->records, 'A successful write must not log a failure');

        if (strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN') {
            $this->assertSame(0600, fileperms($path) & 0777, 'Fingerprint file must have 0600 permissions');
        }
    }

    public function testWriteMasterFingerprintLogsWarningWhenDirectoryIsNotWritable(): void
    {
        $readOnlyDir = $this->makeReadOnlyDir();
        $pidFile = $readOnlyDir . '/workerman.pid';
        $this->configLoader->setWorkermanConfig(['pid_file' => $pidFile]);
        $logger = new ServerManagerRecordingLogger();
        $manager = $this->createManagerWithLogger($logger);

        try {
            $this->invokeWriteMasterFingerprint($manager, false);

            $this->assertFileDoesNotExist($pidFile . '.fingerprint');
            $this->assertSame([], glob($readOnlyDir . '/.*.tmp') ?: []);
            $this->assertCount(1, $logger->records);
            $this->assertSame('warning', $logger->records[0]['level']);
            $this->assertStringContainsString(
                'Failed to write master fingerprint; falling back to cmdline check',
                $logger->records[0]['message'],
            );
        } finally {
            chmod($readOnlyDir, 0700);
        }
    }

    private function createManagerWithLogger(ServerManagerRecordingLogger $logger): ServerManager
    {
        return new ServerManager(
            $this->kernel,
            $this->configLoader,
            $this->processInspector,
            $this->statusFileReader,
            $logger,
        );
    }

    private function invokeWriteMasterFingerprint(ServerManager $manager, bool $daemon): void
    {
        (new \ReflectionMethod($manager, 'writeMasterFingerprint'))->invoke($manager, $daemon);
    }

    private function makeReadOnlyDir(): string
    {
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $this->markTestSkipped('Permission test requires POSIX');
        }

        if (\function_exists('posix_getuid') && \posix_getuid() === 0) {
            $this->markTestSkipped('Permission test cannot work as root');
        }

        $dir = $this->tmpDir . '/read-only-' . \bin2hex(\random_bytes(4));
        mkdir($dir, 0700, true);
        chmod($dir, 0500);

        if (is_writable($dir)) {
            chmod($dir, 0700);
            $this->markTestSkipped('Directory is still writable after chmod');
        }

        return $dir;
    }

    public function testIsRunningReturnsFalseWhenNoPidFile(): void
    {
        $this->assertFalse($this->manager->isRunning());
    }

    public function testIsRunningReturnsFalseWhenPidFileEmpty(): void
    {
        file_put_contents($this->pidFile, '');
        $this->assertFalse($this->manager->isRunning());
    }

    public function testIsRunningReturnsFalseWhenPidFilePointsToInvalidPid(): void
    {
        file_put_contents($this->pidFile, '999999999');
        $this->assertFalse($this->manager->isRunning());
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testIsRunningReturnsTrueWhenMasterIsRunning(): void
    {
        $pid = $this->forkMasterLikeChild();
        file_put_contents($this->pidFile, (string) $pid);

        try {
            $this->assertTrue($this->manager->isRunning());
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testIsRunningReturnsFalseAfterMasterDies(): void
    {
        $pid = $this->forkSleepingChild();
        file_put_contents($this->pidFile, (string) $pid);

        $this->killChildBlocking($pid);

        $this->assertFalse($this->manager->isRunning());
    }

    public function testStopThrowsServerNotRunningExceptionWhenNoPidFile(): void
    {
        try {
            $this->manager->stop();
            $this->fail('Expected ServerNotRunningException was not thrown');
        } catch (ServerNotRunningException $e) {
            $this->assertStringContainsString('not running', $e->getMessage());
            $this->assertStringContainsString('no pid file', $e->getMessage());
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testStopForcefulSendsSIGINT(): void
    {
        $pid = $this->forkMasterLikeChild();
        file_put_contents($this->pidFile, (string) $pid);

        try {
            $result = $this->manager->stop(false);
            pcntl_waitpid($pid, $status);

            $this->assertTrue($result, 'stop() should return true when process is stopped');
            $this->assertFalse($this->isAlive($pid), 'Child should be dead after SIGINT');
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testStopGracefullyReturnsFalseWhenChildIgnoresSIGQUIT(): void
    {
        $pid = $this->forkChildIgnoringSignals();
        file_put_contents($this->pidFile, (string) $pid);

        try {
            $result = $this->manager->stop(true);

            $this->assertFalse($result, 'stop(true) should return false when the child ignores SIGQUIT');
            $this->assertTrue($this->isAlive($pid), 'Child should still be alive after the graceful timeout');
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testStopGracefulSendsSIGQUIT(): void
    {
        $pid = $this->forkMasterLikeChild();
        file_put_contents($this->pidFile, (string) $pid);

        try {
            $result = $this->manager->stop(true);
            pcntl_waitpid($pid, $status);

            $this->assertTrue($result, 'stop() should return true when process is stopped gracefully');
            $this->assertFalse($this->isAlive($pid), 'Child should be dead after SIGQUIT');
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testStopThrowsServerNotRunningExceptionWhenProcessAlreadyDead(): void
    {
        $pid = $this->forkSleepingChild();
        file_put_contents($this->pidFile, (string) $pid);
        $this->killChildBlocking($pid);

        try {
            $this->manager->stop();
            $this->fail('Expected ServerNotRunningException was not thrown');
        } catch (ServerNotRunningException $e) {
            $this->assertStringContainsString('not running', $e->getMessage());
            $this->assertStringContainsString('not alive', $e->getMessage());
            $this->assertStringContainsString((string) $pid, $e->getMessage());
        }
    }

    public function testStopReturnsFalseWhenProcessDoesNotStop(): void
    {
        $pid = $this->forkChildIgnoringSignals();
        file_put_contents($this->pidFile, (string) $pid);

        $this->assertTrue($this->isAlive($pid), 'Child should be alive before stop()');

        try {
            $result = $this->manager->stop(false);
            $this->assertFalse($result, 'stop() should return false when process ignores SIGINT');
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    public function testReloadThrowsServerNotRunningExceptionWhenNoPidFile(): void
    {
        try {
            $this->manager->reload();
            $this->fail('Expected ServerNotRunningException was not thrown');
        } catch (ServerNotRunningException $e) {
            $this->assertStringContainsString('not running', $e->getMessage());
            $this->assertStringContainsString('no pid file', $e->getMessage());
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testReloadSendsSIGUSR1(): void
    {
        $signalFile = $this->tmpDir . '/sigusr1_received';
        $pid = $this->forkMasterLikeChildWithSignalHandler(SIGUSR1, $signalFile);
        file_put_contents($this->pidFile, (string) $pid);

        $this->assertTrue($this->isAlive($pid), 'Child should be alive before reload()');

        try {
            $this->manager->reload(false);
            $this->waitForFile($signalFile, 3);
            $this->assertFileExists($signalFile, 'SIGUSR1 should have been received by child');
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testReloadGracefulSendsSIGUSR2(): void
    {
        $signalFile = $this->tmpDir . '/sigusr2_received';
        $pid = $this->forkMasterLikeChildWithSignalHandler(SIGUSR2, $signalFile);
        file_put_contents($this->pidFile, (string) $pid);

        $this->assertTrue($this->isAlive($pid), 'Child should be alive before reload()');

        try {
            $this->manager->reload(true);
            $this->waitForFile($signalFile, 3);
            $this->assertFileExists($signalFile, 'SIGUSR2 should have been received by child');
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    public function testGetStatusThrowsServerNotRunningExceptionWhenNoPidFile(): void
    {
        try {
            $this->manager->getStatus();
            $this->fail('Expected ServerNotRunningException was not thrown');
        } catch (ServerNotRunningException $e) {
            $this->assertStringContainsString('not running', $e->getMessage());
            $this->assertStringContainsString('no pid file', $e->getMessage());
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testGetStatusReturnsParsedContentFromStatusFile(): void
    {
        $pid = $this->forkMasterLikeChildWithSignalHandler(SIGIOT, $this->statusFile, "ignored header\nworker: running\nmemory: 42MB");
        file_put_contents($this->pidFile, (string) $pid);

        $this->assertTrue($this->isAlive($pid), 'Child should be alive before getStatus()');

        try {
            $status = $this->manager->getStatus();

            $this->assertNotNull($status, 'getStatus() should return content from status file');
            $this->assertStringContainsString('worker: running', $status);
            $this->assertStringContainsString('memory: 42MB', $status);
            $this->assertStringNotContainsString('ignored header', $status, 'First line of status file should be stripped');
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testGetStatusDeletesStatusFileAfterReading(): void
    {
        $pid = $this->forkMasterLikeChildWithSignalHandler(SIGIOT, $this->statusFile, "header\ndata");
        file_put_contents($this->pidFile, (string) $pid);

        try {
            $this->manager->getStatus();
            $this->assertFileDoesNotExist($this->statusFile, 'Status file should be deleted after reading');
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    public function testGetConnectionsThrowsServerNotRunningExceptionWhenNoPidFile(): void
    {
        try {
            $this->manager->getConnections();
            $this->fail('Expected ServerNotRunningException was not thrown');
        } catch (ServerNotRunningException $e) {
            $this->assertStringContainsString('not running', $e->getMessage());
            $this->assertStringContainsString('no pid file', $e->getMessage());
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testGetConnectionsReturnsContentFromConnectionsFile(): void
    {
        $expectedContent = "127.0.0.1:54321\n127.0.0.1:54322";
        $pid = $this->forkMasterLikeChildWithSignalHandler(SIGIO, $this->connectionsFile, $expectedContent);
        file_put_contents($this->pidFile, (string) $pid);

        $this->assertTrue($this->isAlive($pid), 'Child should be alive before getConnections()');

        try {
            $connections = $this->manager->getConnections();

            $this->assertNotNull($connections, 'getConnections() should return content from connections file');
            $this->assertSame($expectedContent, $connections);
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testGetConnectionsDeletesConnectionsFileAfterReading(): void
    {
        $pid = $this->forkMasterLikeChildWithSignalHandler(SIGIO, $this->connectionsFile, "data");
        file_put_contents($this->pidFile, (string) $pid);

        try {
            $this->manager->getConnections();
            $this->assertFileDoesNotExist($this->connectionsFile, 'Connections file should be deleted after reading');
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testGetStatusReturnsNullWhenStatusFileNotCreated(): void
    {
        $pid = $this->forkChildIgnoringSignal(SIGIOT);
        file_put_contents($this->pidFile, (string) $pid);

        try {
            $status = $this->manager->getStatus();
            $this->assertNull($status, 'getStatus() should return null when no status file appears');
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testGetConnectionsReturnsNullWhenFileNotCreated(): void
    {
        $pid = $this->forkChildIgnoringSignal(SIGIO);
        file_put_contents($this->pidFile, (string) $pid);

        try {
            $connections = $this->manager->getConnections();
            $this->assertNull($connections, 'getConnections() should return null when no connections file appears');
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testStartThrowsServerAlreadyRunningExceptionWhenRunning(): void
    {
        $pid = $this->forkMasterLikeChild();
        file_put_contents($this->pidFile, (string) $pid);

        try {
            $this->expectException(ServerAlreadyRunningException::class);
            $this->manager->start();
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testRestartThrowsServerStopFailedExceptionWhenStopFails(): void
    {
        $pid = $this->forkChildIgnoringSignals();
        file_put_contents($this->pidFile, (string) $pid);

        try {
            $this->expectException(ServerStopFailedException::class);
            $this->manager->restart();
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testRestartWithAStatusFileAsPidFileKeepsTheRunningServer(): void
    {
        $this->pidFile = $this->tmpDir . '/app.status';
        $this->configLoader->setWorkermanConfig(['pid_file' => $this->pidFile, 'stop_timeout' => 0]);
        $pid = $this->forkMasterLikeChild();
        file_put_contents($this->pidFile, (string) $pid);

        try {
            $this->manager->restart();
            $this->fail('The restart must be refused.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('The "pid_file" option cannot end with ".status"', $e->getMessage());
            $this->assertStringContainsString('The running server was not stopped.', $e->getMessage());
            $this->assertTrue($this->isAlive($pid));
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testPrepareWorkerStartKeepsDaemonModeWhenGracefulIsAlsoSet(): void
    {
        $fixture = __DIR__ . '/Fixtures/prepare_worker_start_test.php';
        $process = proc_open(
            [...IsolatedPhp::command(), $fixture],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);

        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), 'prepareWorkerStart fixture failed: ' . $errors);

        $result = json_decode($output, true);
        $this->assertIsArray($result);

        $this->assertTrue($result[0]['daemon'], 'restart -g -d must still daemonize');
        $this->assertSame('restart -d -g', $result[0]['command']);
        $this->assertFalse($result[1]['daemon'], 'start -g must stay in the foreground');
        $this->assertSame('start -g', $result[1]['command']);
    }

    /**
     * @return iterable<string, array{ServerAction, bool, bool, string}>
     */
    public static function prepareWorkerStartProvider(): iterable
    {
        yield 'start in the foreground' => [ServerAction::START, false, false, 'start'];
        yield 'start in daemon mode' => [ServerAction::START, true, false, 'start -d'];
        yield 'restart in daemon mode with graceful stop' => [ServerAction::RESTART, true, true, 'restart -d -g'];
    }

    #[DataProvider('prepareWorkerStartProvider')]
    #[RequiresPhpExtension('pcntl')]
    public function testPrepareWorkerStartBuildsWorkerCommand(
        ServerAction $action,
        bool $daemon,
        bool $graceful,
        string $expectedCommand,
    ): void {
        $method = new \ReflectionMethod($this->manager, 'prepareWorkerStart');
        $method->invoke($this->manager, $action, $daemon, $graceful);

        $this->assertSame($expectedCommand, Worker::$command);
        $this->assertSame($daemon, Worker::$daemonize);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testPrepareWorkerStartResetsSignalHandlersToDefault(): void
    {
        \pcntl_signal(\SIGUSR1, static function (): void {
        });
        $this->assertIsCallable(\pcntl_signal_get_handler(\SIGUSR1), 'The test handler must be installed');

        $method = new \ReflectionMethod($this->manager, 'prepareWorkerStart');
        $method->invoke($this->manager, ServerAction::START, false, false);

        $this->assertSame(\SIG_DFL, \pcntl_signal_get_handler(\SIGUSR1));
    }

    public function testConsumeFileReturnsContentAndRemovesTempFile(): void
    {
        $file = $this->tmpDir . '/test.status';
        file_put_contents($file, 'hello world');

        $reflection = new \ReflectionClass($this->manager);
        $method = $reflection->getMethod('consumeFile');
        $result = $method->invoke($this->manager, $file);

        $this->assertSame('hello world', $result);
        $this->assertFileDoesNotExist($file);
    }

    public function testConsumeFileReturnsNullWhenFileDoesNotExist(): void
    {
        $file = $this->tmpDir . '/nonexistent.status';

        $reflection = new \ReflectionClass($this->manager);
        $method = $reflection->getMethod('consumeFile');
        $result = $method->invoke($this->manager, $file);

        $this->assertNull($result);
    }

    public function testConsumeFileReturnsNullWhenFileIsEmpty(): void
    {
        $file = $this->tmpDir . '/empty.status';
        file_put_contents($file, '');

        $reflection = new \ReflectionClass($this->manager);
        $method = $reflection->getMethod('consumeFile');
        $result = $method->invoke($this->manager, $file);

        $this->assertNull($result);
    }

    public function testConsumeFileCreatesNoOrphanedTempFiles(): void
    {
        $file = $this->tmpDir . '/cleanup.status';
        file_put_contents($file, 'data');

        $reflection = new \ReflectionClass($this->manager);
        $method = $reflection->getMethod('consumeFile');
        $method->invoke($this->manager, $file);

        $remaining = glob($this->tmpDir . '/.cleanup.status.*.tmp');
        $this->assertEmpty($remaining, 'No orphaned temp files should remain after consumeFile');
    }

    public function testConsumeFileRemovesOriginalInodeAfterRename(): void
    {
        $file = $this->tmpDir . '/inode.status';
        file_put_contents($file, 'inode-data');

        $reflection = new \ReflectionClass($this->manager);
        $method = $reflection->getMethod('consumeFile');
        $method->invoke($this->manager, $file);

        clearstatcache(true, $file);
        $this->assertFileDoesNotExist($file);

        file_put_contents($file, 'new-data');
        $this->assertFileExists($file);
        $this->assertSame('new-data', file_get_contents($file));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testIsRunningUsesFingerprintWhenAvailable(): void
    {
        $pid = $this->forkSleepingChild();
        file_put_contents($this->pidFile, (string) $pid);

        $fingerprintPath = $this->pidFile . '.fingerprint';
        $matchingFingerprint = new \CrazyGoat\WorkermanBundle\MasterFingerprint(
            pid: $pid,
            startTime: \CrazyGoat\WorkermanBundle\MasterFingerprint::readStartTimeForPid($pid),
            uid: \posix_getuid(),
        );
        $matchingFingerprint->writeTo($fingerprintPath);

        try {
            $this->assertTrue(
                $this->manager->isRunning(),
                'isRunning() must return true when fingerprint matches the PID file PID',
            );
        } finally {
            $this->killChildBlocking($pid);
            @unlink($fingerprintPath);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testIsRunningWithoutFingerprintRejectsPlainPhpProcess(): void
    {
        $pid = $this->forkSleepingChild();
        file_put_contents($this->pidFile, (string) $pid);

        $fingerprintPath = $this->pidFile . '.fingerprint';
        @unlink($fingerprintPath);

        try {
            $this->assertFalse(
                $this->manager->isRunning(),
                'isRunning() must reject a plain PHP process without a fingerprint',
            );
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresOperatingSystem('Linux')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testIsRunningWithoutFingerprintAcceptsMasterTitleProcess(): void
    {
        $pid = $this->forkChildWithMasterTitle();
        file_put_contents($this->pidFile, (string) $pid);

        $fingerprintPath = $this->pidFile . '.fingerprint';
        @unlink($fingerprintPath);

        try {
            $this->assertTrue(
                $this->manager->isRunning(),
                'isRunning() must accept a process carrying the Workerman master title',
            );
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testIsRunningRejectsUnrelatedProcessWithFingerprint(): void
    {
        $pid = $this->forkSleepingChild();
        file_put_contents($this->pidFile, (string) $pid);

        $fingerprintPath = $this->pidFile . '.fingerprint';
        $mismatchedFingerprint = new \CrazyGoat\WorkermanBundle\MasterFingerprint(
            pid: $pid + 1_000_000,
            startTime: 0,
            uid: \posix_getuid(),
        );
        $mismatchedFingerprint->writeTo($fingerprintPath);

        try {
            $this->assertFalse(
                $this->manager->isRunning(),
                'isRunning() must return false when fingerprint PID does not match the PID file PID',
            );
        } finally {
            $this->killChildBlocking($pid);
            @unlink($fingerprintPath);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testStopRefusesToSignalUnrelatedProcessWithFingerprint(): void
    {
        $pid = $this->forkSleepingChild();
        file_put_contents($this->pidFile, (string) $pid);

        $fingerprintPath = $this->pidFile . '.fingerprint';
        $mismatchedFingerprint = new \CrazyGoat\WorkermanBundle\MasterFingerprint(
            pid: $pid + 1_000_000,
            startTime: 0,
            uid: \posix_getuid(),
        );
        $mismatchedFingerprint->writeTo($fingerprintPath);

        try {
            $thrown = false;
            try {
                $this->manager->stop();
            } catch (\CrazyGoat\WorkermanBundle\Exception\ServerNotRunningException $e) {
                $thrown = true;
                $this->assertStringContainsString('Cannot verify', $e->getMessage());
                $this->assertStringContainsString((string) $pid, $e->getMessage());
                $this->assertStringContainsString('does not match', $e->getMessage());
            }

            $this->assertTrue(
                $thrown,
                'stop() must throw ServerNotRunningException when fingerprint PID does not match',
            );
            $this->assertTrue(
                $this->isAlive($pid),
                'Child must still be alive after stop() refused to signal',
            );
        } finally {
            $this->killChildBlocking($pid);
            @unlink($fingerprintPath);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testReloadRefusesToSignalUnrelatedProcessWithFingerprint(): void
    {
        $pid = $this->forkSleepingChild();
        file_put_contents($this->pidFile, (string) $pid);

        $fingerprintPath = $this->pidFile . '.fingerprint';
        $mismatchedFingerprint = new \CrazyGoat\WorkermanBundle\MasterFingerprint(
            pid: $pid + 1_000_000,
            startTime: 0,
            uid: \posix_getuid(),
        );
        $mismatchedFingerprint->writeTo($fingerprintPath);

        try {
            $thrown = false;
            try {
                $this->manager->reload();
            } catch (\CrazyGoat\WorkermanBundle\Exception\ServerNotRunningException $e) {
                $thrown = true;
                $this->assertStringContainsString('Cannot verify', $e->getMessage());
                $this->assertStringContainsString((string) $pid, $e->getMessage());
                $this->assertStringContainsString('does not match', $e->getMessage());
            }

            $this->assertTrue(
                $thrown,
                'reload() must throw ServerNotRunningException when fingerprint PID does not match',
            );
            $this->assertTrue(
                $this->isAlive($pid),
                'Child must still be alive after reload() refused to signal',
            );
        } finally {
            $this->killChildBlocking($pid);
            @unlink($fingerprintPath);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testStopRefusesToSignalPlainPhpProcessWithoutFingerprint(): void
    {
        $pid = $this->forkSleepingChild();
        file_put_contents($this->pidFile, (string) $pid);

        $fingerprintPath = $this->pidFile . '.fingerprint';
        @unlink($fingerprintPath);

        try {
            $thrown = false;
            try {
                $this->manager->stop();
            } catch (\CrazyGoat\WorkermanBundle\Exception\ServerNotRunningException $e) {
                $thrown = true;
                $this->assertStringContainsString('Cannot verify', $e->getMessage());
                $this->assertStringContainsString((string) $pid, $e->getMessage());
                $this->assertStringContainsString('no fingerprint sidecar', $e->getMessage());
            }

            $this->assertTrue(
                $thrown,
                'stop() must throw ServerNotRunningException for a plain PHP process without a fingerprint',
            );
            $this->assertTrue(
                $this->isAlive($pid),
                'Plain PHP child must still be alive after stop() refused to signal',
            );
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testReloadRefusesToSignalPlainPhpProcessWithoutFingerprint(): void
    {
        $pid = $this->forkSleepingChild();
        file_put_contents($this->pidFile, (string) $pid);

        $fingerprintPath = $this->pidFile . '.fingerprint';
        @unlink($fingerprintPath);

        try {
            $thrown = false;
            try {
                $this->manager->reload();
            } catch (\CrazyGoat\WorkermanBundle\Exception\ServerNotRunningException $e) {
                $thrown = true;
                $this->assertStringContainsString('Cannot verify', $e->getMessage());
                $this->assertStringContainsString((string) $pid, $e->getMessage());
                $this->assertStringContainsString('no fingerprint sidecar', $e->getMessage());
            }

            $this->assertTrue(
                $thrown,
                'reload() must throw ServerNotRunningException for a plain PHP process without a fingerprint',
            );
            $this->assertTrue(
                $this->isAlive($pid),
                'Plain PHP child must still be alive after reload() refused to signal',
            );
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testGetStatusRefusesToSignalPlainPhpProcessWithoutFingerprint(): void
    {
        $pid = $this->forkSleepingChild();
        file_put_contents($this->pidFile, (string) $pid);

        $fingerprintPath = $this->pidFile . '.fingerprint';
        @unlink($fingerprintPath);

        try {
            $thrown = false;
            try {
                $this->manager->getStatus();
            } catch (\CrazyGoat\WorkermanBundle\Exception\ServerNotRunningException $e) {
                $thrown = true;
                $this->assertStringContainsString('Cannot verify', $e->getMessage());
                $this->assertStringContainsString((string) $pid, $e->getMessage());
                $this->assertStringContainsString('no fingerprint sidecar', $e->getMessage());
            }

            $this->assertTrue(
                $thrown,
                'getStatus() must throw ServerNotRunningException for a plain PHP process without a fingerprint',
            );
            $this->assertTrue(
                $this->isAlive($pid),
                'Plain PHP child must still be alive after getStatus() refused to signal',
            );
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testGetConnectionsRefusesToSignalPlainPhpProcessWithoutFingerprint(): void
    {
        $pid = $this->forkSleepingChild();
        file_put_contents($this->pidFile, (string) $pid);

        $fingerprintPath = $this->pidFile . '.fingerprint';
        @unlink($fingerprintPath);

        try {
            $thrown = false;
            try {
                $this->manager->getConnections();
            } catch (\CrazyGoat\WorkermanBundle\Exception\ServerNotRunningException $e) {
                $thrown = true;
                $this->assertStringContainsString('Cannot verify', $e->getMessage());
                $this->assertStringContainsString((string) $pid, $e->getMessage());
                $this->assertStringContainsString('no fingerprint sidecar', $e->getMessage());
            }

            $this->assertTrue(
                $thrown,
                'getConnections() must throw ServerNotRunningException for a plain PHP process without a fingerprint',
            );
            $this->assertTrue(
                $this->isAlive($pid),
                'Plain PHP child must still be alive after getConnections() refused to signal',
            );
        } finally {
            $this->killChildBlocking($pid);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testStopRemovesFingerprintFileAfterSuccessfulStop(): void
    {
        $pid = $this->forkSleepingChild();
        file_put_contents($this->pidFile, (string) $pid);

        $fingerprintPath = $this->pidFile . '.fingerprint';
        $matchingFingerprint = new \CrazyGoat\WorkermanBundle\MasterFingerprint(
            pid: $pid,
            startTime: \CrazyGoat\WorkermanBundle\MasterFingerprint::readStartTimeForPid($pid),
            uid: \posix_getuid(),
        );
        $matchingFingerprint->writeTo($fingerprintPath);

        $this->assertFileExists($fingerprintPath, 'Fingerprint file should exist before stop()');

        try {
            $result = $this->manager->stop(false);
            pcntl_waitpid($pid, $status);

            $this->assertTrue($result, 'stop() should return true when process is stopped');
            $this->assertFileDoesNotExist(
                $fingerprintPath,
                'Fingerprint file should be removed after successful stop()',
            );
        } finally {
            $this->killChildBlocking($pid);
            @unlink($fingerprintPath);
        }
    }

    public function testConsumeFileDoesNotDeleteSymlinkTarget(): void
    {
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $this->markTestSkipped('Symlink test requires POSIX');
        }

        $victim = $this->tmpDir . '/victim.txt';
        file_put_contents($victim, 'sensitive data');

        $statusFile = $this->tmpDir . '/symlinked.status';
        symlink($victim, $statusFile);

        $this->assertTrue(is_link($statusFile), 'Status file should be a symlink');

        $reflection = new \ReflectionClass($this->manager);
        $method = $reflection->getMethod('consumeFile');
        $result = $method->invoke($this->manager, $statusFile);

        $this->assertSame('sensitive data', $result);

        clearstatcache(true, $statusFile);
        $this->assertFileDoesNotExist($statusFile);

        $this->assertFileExists($victim, 'Symlink target must not be deleted');
        $this->assertSame('sensitive data', file_get_contents($victim));

        $remaining = glob($this->tmpDir . '/.symlinked.status.*.tmp');
        $this->assertEmpty($remaining, 'No orphaned temp files should remain after consumeFile');
    }

    private function forkSleepingChild(): int
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->markTestSkipped('pcntl_fork failed');
        }

        if ($pid === 0) {
            for (;;) {
                sleep(1);
            }
        }

        return $pid;
    }

    private function forkMasterLikeChild(): int
    {
        $marker = \sys_get_temp_dir() . '/workerman_master_title_' . \bin2hex(\random_bytes(4));
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->markTestSkipped('pcntl_fork failed');
        }

        if ($pid === 0) {
            $this->execAsMasterTitle($marker);
        }

        $this->waitForFile($marker, 3);
        @\unlink($marker);
        $this->writeMatchingFingerprint($pid);

        return $pid;
    }

    private function forkMasterLikeChildWithSignalHandler(int $signal, string $signalFile, ?string $content = null): int
    {
        $readyMarker = $this->tmpDir . '/child_ready_' . bin2hex(random_bytes(4));
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->markTestSkipped('pcntl_fork failed');
        }

        if ($pid === 0) {
            pcntl_async_signals(true);

            pcntl_signal($signal, static function () use ($signalFile, $content): void {
                file_put_contents($signalFile, $content ?? 'received');
            });

            @touch($readyMarker);

            for (;;) {
                usleep(100_000);
            }
        }

        $this->writeMatchingFingerprint($pid);
        $this->waitForChildReadyOrKill($readyMarker, $pid);

        return $pid;
    }

    private function forkChildWithMasterTitle(): int
    {
        $marker = \sys_get_temp_dir() . '/workerman_master_title_' . \bin2hex(\random_bytes(4));
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->markTestSkipped('pcntl_fork failed');
        }

        if ($pid === 0) {
            $this->execAsMasterTitle($marker);
        }

        $this->waitForFile($marker, 3);
        @\unlink($marker);

        return $pid;
    }

    private function writeMatchingFingerprint(int $pid): void
    {
        $fingerprint = new \CrazyGoat\WorkermanBundle\MasterFingerprint(
            pid: $pid,
            startTime: \CrazyGoat\WorkermanBundle\MasterFingerprint::readStartTimeForPid($pid),
            uid: \posix_getuid(),
        );
        $fingerprint->writeTo($this->pidFile . '.fingerprint');
    }

    private function execAsMasterTitle(string $marker): never
    {
        $title = 'WorkerMan: master process  start_file=' . __FILE__;
        $script = <<<'PHP'
pcntl_async_signals(true);
pcntl_signal(SIGINT, static function (): void { exit(0); });
pcntl_signal(SIGQUIT, static function (): void { exit(0); });
pcntl_signal(SIGTERM, static function (): void { exit(0); });
touch(__MARKER__);
while (true) {
    sleep(1);
}
PHP;
        $script = str_replace('__MARKER__', var_export($marker, true), $script);
        $command = 'exec -a ' . escapeshellarg($title)
            . ' ' . escapeshellarg(\PHP_BINARY)
            . ' -r ' . escapeshellarg($script)
            . ' < /dev/null > /dev/null 2>&1';

        pcntl_exec('/bin/bash', ['-c', $command]);
        \fwrite(\STDERR, 'Unable to exec master-title process' . \PHP_EOL);
        exit(1);
    }

    private function forkChildIgnoringSignals(): int
    {
        $readyMarker = $this->tmpDir . '/child_ready_' . bin2hex(random_bytes(4));
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->markTestSkipped('pcntl_fork failed');
        }

        if ($pid === 0) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, static function (): void {
            });
            pcntl_signal(SIGQUIT, static function (): void {
            });
            @touch($readyMarker);
            for (;;) {
                usleep(100_000);
            }
        }

        $this->writeMatchingFingerprint($pid);
        $this->waitForChildReadyOrKill($readyMarker, $pid);

        return $pid;
    }

    private function forkChildIgnoringSignal(int $signal): int
    {
        $readyMarker = $this->tmpDir . '/child_ready_' . bin2hex(random_bytes(4));
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->markTestSkipped('pcntl_fork failed');
        }

        if ($pid === 0) {
            pcntl_async_signals(true);
            pcntl_signal($signal, static function (): void {
            });
            @touch($readyMarker);
            for (;;) {
                usleep(100_000);
            }
        }

        $this->writeMatchingFingerprint($pid);
        $this->waitForChildReadyOrKill($readyMarker, $pid);

        return $pid;
    }

    private function waitForFile(string $path, int $timeout): void
    {
        Wait::until(static fn(): bool => file_exists($path), $timeout);
    }

    private function waitForChildReady(string $marker): void
    {
        $ready = Wait::until(static fn(): bool => file_exists($marker), 5);
        @unlink($marker);
        $this->assertTrue($ready, 'Child did not install signal handlers within 5s');
    }

    private function waitForChildReadyOrKill(string $marker, int $pid): void
    {
        try {
            $this->waitForChildReady($marker);
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            $this->killChildBlocking($pid);
            throw $e;
        }
    }

    private function isAlive(int $pid): bool
    {
        return $pid > 0 && posix_kill($pid, 0);
    }

    private function killChildBlocking(int $pid): void
    {
        if ($this->isAlive($pid)) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
    }

    private function removeDir(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            if ($file->isDir()) {
                @rmdir($file->getRealPath());
            } else {
                @unlink($file->getRealPath());
            }
        }

        @rmdir($path);
    }
}

final class ServerManagerRecordingLogger extends \Psr\Log\AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => (string) $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
