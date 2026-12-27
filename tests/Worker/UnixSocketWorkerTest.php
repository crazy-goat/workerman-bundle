<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Exception\UnixSocketException;
use CrazyGoat\WorkermanBundle\Util\Wait;
use CrazyGoat\WorkermanBundle\Worker\UnixSocketWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Workerman\Protocols\Http;
use Workerman\Worker;

final class UnixSocketWorkerTest extends TestCase
{
    private string $dir = '';

    /** @var array<mixed> */
    private array $workers = [];

    /** @var array<mixed> */
    private array $pidMap = [];

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/wmb991u-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
        $this->workers = (array) (new \ReflectionProperty(Worker::class, 'workers'))->getValue();
        $this->pidMap = (array) (new \ReflectionProperty(Worker::class, 'pidMap'))->getValue();
    }

    protected function tearDown(): void
    {
        foreach (Worker::getAllWorkers() as $worker) {
            if ($worker instanceof UnixSocketWorker) {
                $worker->unlisten();
            }
        }
        (new \ReflectionProperty(Worker::class, 'workers'))->setValue(null, $this->workers);
        (new \ReflectionProperty(Worker::class, 'pidMap'))->setValue(null, $this->pidMap);

        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    #[DataProvider('provideModes')]
    public function testModeIsExactUnderAnyUmask(?string $mode, int $expected, int $umask): void
    {
        $previous = \umask($umask);
        try {
            $this->listen($mode === null ? [] : ['socket_mode' => $mode]);
            self::assertSame($umask, \umask(), 'The umask must be restored');
        } finally {
            \umask($previous);
        }

        self::assertSame($expected, \fileperms($this->dir . '/s') & 0777);
    }

    /** @return iterable<string, array{?string, int, int}> */
    public static function provideModes(): iterable
    {
        yield 'default in daemon mode' => [null, 0660, 0];
        yield 'owner only' => ['0600', 0600, 0];
        yield 'open, strict umask' => ['666', 0666, 0077];
    }

    public function testOwnerAndGroupAreApplied(): void
    {
        $groups = \array_diff((array) \posix_getgroups(), [\posix_getegid()]);
        $group = (int) ($groups === [] ? \posix_getegid() : \reset($groups));
        $user = \posix_getpwuid(\posix_geteuid());
        self::assertIsArray($user);

        $this->listen(['socket_user' => $user['name'], 'socket_group' => $group]);

        self::assertSame($group, \filegroup($this->dir . '/s'));
    }

    public function testListenWaitsForAServerThatStartsAtTheSameTime(): void
    {
        $directory = \fopen($this->dir, 'r');
        self::assertIsResource($directory);
        self::assertTrue(\flock($directory, \LOCK_EX));
        $pid = \pcntl_fork();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            try {
                \fclose($directory);
                \file_put_contents($this->dir . '/ready', '');
                $this->listen([]);
                \file_put_contents($this->dir . '/result', 'listens');
            } catch (\Throwable $e) {
                \file_put_contents($this->dir . '/result', $e->getMessage());
            } finally {
                \posix_kill(\posix_getpid(), \SIGKILL);
            }
        }

        try {
            self::assertTrue(Wait::until(fn(): bool => \file_exists($this->dir . '/ready'), 10));
            self::assertFalse(Wait::until(fn(): bool => \file_exists($this->dir . '/s'), 1), 'The server did not wait for the lock');
            $first = \stream_socket_server('unix://' . $this->dir . '/s');
            self::assertIsResource($first);
            \flock($directory, \LOCK_UN);
            self::assertTrue(Wait::until(function (): bool {
                \clearstatcache();

                return \file_exists($this->dir . '/result') && \filesize($this->dir . '/result') > 0;
            }, 10));
            self::assertStringContainsString('Another server listens', (string) \file_get_contents($this->dir . '/result'));
        } finally {
            \fclose($directory);
            \pcntl_waitpid($pid, $status);
        }
    }

    public function testALockOfAnotherProcessDoesNotBlockTheStart(): void
    {
        $directory = \fopen($this->dir, 'r');
        self::assertIsResource($directory);
        self::assertTrue(\flock($directory, \LOCK_EX));
        $worker = new UnixSocketWorker($this->dir . '/s', ['name' => 'web']);
        (new \ReflectionProperty(UnixSocketWorker::class, 'lockSeconds'))->setValue($worker, 0);

        $logFile = Worker::$logFile;
        Worker::$logFile = $this->dir . '/log';

        try {
            $worker->listen(false);

            self::assertSame('socket', \filetype($this->dir . '/s'));
            self::assertStringContainsString('starts without the lock', (string) \file_get_contents($this->dir . '/log'));
        } finally {
            Worker::$logFile = $logFile;
            \fclose($directory);
        }
    }

    public function testASecondListenKeepsTheSocketForTheRemovalAtStop(): void
    {
        $worker = new UnixSocketWorker($this->dir . '/s', ['name' => 'web']);
        $socket = \stream_socket_server('unix://' . $this->dir . '/s');
        self::assertIsResource($socket);
        (new \ReflectionProperty(Worker::class, 'mainSocket'))->setValue($worker, $socket);
        (new \ReflectionProperty(Worker::class, 'pauseAccept'))->setValue($worker, true);
        $worker->transport = 'unix';

        $worker->listen(false);
        $worker->keepSocketOfAnotherServer();

        self::assertSame('unix', $worker->transport);
    }

    public function testSymlinkTargetIsNotTouchedWhenPermissionsAreApplied(): void
    {
        $victim = $this->dir . '/victim';
        \touch($victim);
        \chmod($victim, 0600);
        $before = [\filegroup($victim), \fileperms($victim)];
        \symlink($victim, $this->dir . '/s');
        $groups = \array_diff((array) \posix_getgroups(), [\posix_getegid()]);
        $worker = new UnixSocketWorker($this->dir . '/s', [
            'name' => 'web',
            'socket_group' => (int) ($groups === [] ? \posix_getegid() : \reset($groups)),
        ]);

        (new \ReflectionMethod($worker, 'applyPermissions'))->invoke($worker);

        \clearstatcache();
        self::assertSame($before, [\filegroup($victim), \fileperms($victim)]);
    }

    public function testWorkerAccountsAreHiddenFromWorkermanAndRestored(): void
    {
        $worker = new UnixSocketWorker($this->dir . '/s', ['name' => 'web']);
        $worker->protocol = Http::class;
        $worker->user = 'no-such-user-991';
        $worker->group = 'no-such-group-991';

        if (\posix_geteuid() === 0) {
            $worker->user = 'root';
            $worker->group = '';
        }
        $accounts = [$worker->user, $worker->group];

        $warnings = [];
        \set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            $worker->listen(false);
        } finally {
            \restore_error_handler();
        }

        self::assertSame([], $warnings);
        self::assertSame($accounts, [$worker->user, $worker->group]);
    }

    public function testWorkerAccountsAreRestoredWhenListenFails(): void
    {
        $worker = new UnixSocketWorker($this->dir . '/s', ['name' => 'web']);
        $worker->protocol = 'no-such-scheme';
        $worker->transport = 'no-such-transport';
        $worker->user = 'web-user';
        $worker->group = 'web-group';

        \set_error_handler(static fn(): bool => true);
        $failure = null;
        try {
            $worker->listen(false);
        } catch (\Throwable $e) {
            $failure = $e;
        } finally {
            \restore_error_handler();
        }
        self::assertNotNull($failure);

        self::assertSame(['web-user', 'web-group'], [$worker->user, $worker->group]);
    }

    public function testNumericStringIsAnId(): void
    {
        $groups = \array_diff((array) \posix_getgroups(), [\posix_getegid()]);
        $group = (int) ($groups === [] ? \posix_getegid() : \reset($groups));

        $this->listen(['socket_user' => (string) \posix_geteuid(), 'socket_group' => (string) $group]);

        \clearstatcache();
        self::assertSame($group, \filegroup($this->dir . '/s'));
    }

    public function testForbiddenOwnerFailsAndRemovesTheSocket(): void
    {
        if (\posix_geteuid() === 0) {
            self::markTestSkipped('root may change the owner.');
        }

        try {
            $this->listen(['socket_user' => 'root']);
            self::fail('Expected an exception');
        } catch (UnixSocketException $e) {
            self::assertStringContainsString('socket_user', $e->getMessage());
        }

        self::assertFileDoesNotExist($this->dir . '/s');
    }

    public function testStaleSocketIsReplaced(): void
    {
        $stale = \stream_socket_server('unix://' . $this->dir . '/s');
        self::assertIsResource($stale);
        \fclose($stale);

        $this->listen([]);

        $client = \stream_socket_client('unix://' . $this->dir . '/s');
        self::assertIsResource($client);
        \fclose($client);
    }

    public function testLiveSocketIsNotStolen(): void
    {
        $live = \stream_socket_server('unix://' . $this->dir . '/s');
        self::assertIsResource($live);
        $inode = \fileinode($this->dir . '/s');

        try {
            $this->listen([]);
            self::fail('Expected an exception');
        } catch (UnixSocketException $e) {
            self::assertStringContainsString('Another server listens', $e->getMessage());
        } finally {
            \clearstatcache();
            self::assertSame($inode, \fileinode($this->dir . '/s'));
            \fclose($live);
        }
    }

    public function testSymlinkIsNotRemoved(): void
    {
        \symlink($this->dir . '/nowhere', $this->dir . '/s');

        $this->expectException(UnixSocketException::class);
        $this->expectExceptionMessage('is not a socket');

        $this->listen([]);
    }

    public function testMissingDirectory(): void
    {
        $this->expectException(UnixSocketException::class);
        $this->expectExceptionMessage('does not exist');

        (new UnixSocketWorker($this->dir . '/missing/s', ['name' => 'web']))->assertSocketAvailable();
    }

    /**
     * @param array{socket_mode?: mixed, socket_user?: mixed, socket_group?: mixed, reuse_port?: bool} $options
     */
    #[DataProvider('provideInvalidConfig')]
    public function testInvalidConfig(string $path, array $options, string $message): void
    {
        $this->expectException(UnixSocketException::class);
        $this->expectExceptionMessage($message);

        new UnixSocketWorker($path, ['name' => 'web', ...$options]);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function provideInvalidConfig(): iterable
    {
        yield 'relative path' => ['var/app.sock', [], 'must be absolute'];
        yield 'empty path' => ['', [], 'must be absolute'];
        yield 'inside a PHAR' => ['phar:///app.phar/var/app.sock', [], 'inside a PHAR archive'];
        yield 'too long' => ['/' . \str_repeat('a', 120), [], 'too long'];
        yield 'reuse_port' => ['/run/app.sock', ['reuse_port' => true], 'reuse_port'];
        yield 'mode not octal' => ['/run/app.sock', ['socket_mode' => '0888'], 'socket_mode'];
        yield 'mode as integer' => ['/run/app.sock', ['socket_mode' => 432], 'socket_mode'];
        yield 'unknown user' => ['/run/app.sock', ['socket_user' => 'no-such-user-991'], 'socket_user'];
        yield 'unknown group' => ['/run/app.sock', ['socket_group' => 'no-such-group-991'], 'socket_group'];
    }

    public function testRootWarnsAboutASocketDirectoryOfAnotherUser(): void
    {
        $this->requireRoot();
        \chown($this->dir, 'nobody');

        self::assertStringContainsString(\sprintf('[WARN] A user other than root can change "%s"', $this->dir), $this->listenLog());
    }

    public function testRootDoesNotWarnAboutASocketDirectoryThatOnlyRootCanWrite(): void
    {
        $this->requireRoot();

        self::assertStringNotContainsString('[WARN]', $this->listenLog());
    }

    private function requireRoot(): void
    {
        if (\posix_geteuid() !== 0 || \posix_getpwnam('nobody') === false) {
            self::markTestSkipped('Needs root and the user "nobody".');
        }
    }

    private function listenLog(): string
    {
        $log = $this->dir . '/workerman.log';
        [$logFile, $daemonize] = [Worker::$logFile, Worker::$daemonize];
        Worker::$logFile = $log;
        Worker::$daemonize = true;
        try {
            $this->listen([]);
        } finally {
            [Worker::$logFile, Worker::$daemonize] = [$logFile, $daemonize];
        }

        return \is_file($log) ? (string) \file_get_contents($log) : '';
    }

    /**
     * @param array{socket_mode?: string, socket_user?: string, socket_group?: int|string} $options
     */
    private function listen(array $options): void
    {
        $worker = new UnixSocketWorker($this->dir . '/s', ['name' => 'web', ...$options]);
        $worker->protocol = Http::class;
        $worker->listen(false);
    }
}
