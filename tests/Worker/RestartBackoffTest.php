<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Worker\RestartBackoff;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Workerman\Worker;

final class RestartBackoffTest extends TestCase
{
    private string $tempDir;

    /** @var list<int> */
    private array $sleeps = [];

    private int $now = 1_000;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/restart-backoff-' . uniqid();
        mkdir($this->tempDir, 0700, true);
        $this->sleeps = [];
        $this->now = 1_000;
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tempDir)) {
            return;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->tempDir);
    }

    public function testFirstStartDoesNotWait(): void
    {
        $backoff = $this->backoff(delay: 1);

        $backoff->beforeStart('slot', 'Process', 'worker', $this->noopLog());

        $this->assertSame([], $this->sleeps);
    }

    public function testDelayDoublesAndIsCappedAtMaxDelay(): void
    {
        $backoff = $this->backoff(delay: 1, maxDelay: 5);

        for ($i = 0; $i < 6; $i++) {
            $backoff->beforeStart('slot', 'Process', 'worker', $this->noopLog());
        }

        $this->assertSame([1, 2, 4, 5, 5], $this->sleeps);
    }

    public function testCounterResetsAfterAHealthyRun(): void
    {
        $backoff = $this->backoff(delay: 1, healthyAfter: 30);

        $backoff->beforeStart('slot', 'Process', 'worker', $this->noopLog());
        $backoff->beforeStart('slot', 'Process', 'worker', $this->noopLog());
        $backoff->beforeStart('slot', 'Process', 'worker', $this->noopLog());
        $this->assertSame([1, 2], $this->sleeps);

        $this->now += 30;
        $backoff->beforeStart('slot', 'Process', 'worker', $this->noopLog());
        $this->assertSame([1, 2], $this->sleeps);

        $backoff->beforeStart('slot', 'Process', 'worker', $this->noopLog());
        $this->assertSame([1, 2, 1], $this->sleeps);
    }

    public function testUnhealthyLineIsWrittenOnceAtMaxFailures(): void
    {
        $logs = [];
        $backoff = $this->backoff(delay: 1, maxFailures: 3);

        for ($i = 0; $i < 5; $i++) {
            $backoff->beforeStart('slot', 'Process', 'Queue consumer', static function (string $message) use (&$logs): void {
                $logs[] = $message;
            });
        }

        $this->assertSame(
            ['Process "Queue consumer" is unhealthy: 3 fast restarts'],
            $logs,
        );
    }

    public function testMaxFailuresOneLogsOnTheSecondStart(): void
    {
        $logs = [];
        $backoff = $this->backoff(delay: 1, maxFailures: 1);

        $backoff->beforeStart('slot', 'Process', 'worker', static function (string $message) use (&$logs): void {
            $logs[] = $message;
        });
        $this->assertSame([], $logs, 'A healthy first start must not be reported as a failure');

        $backoff->beforeStart('slot', 'Process', 'worker', static function (string $message) use (&$logs): void {
            $logs[] = $message;
        });
        $this->assertSame(['Process "worker" is unhealthy: 1 fast restarts'], $logs);
    }

    public function testMaxFailuresZeroTurnsTheUnhealthyLineOff(): void
    {
        $logs = [];
        $backoff = $this->backoff(delay: 1, maxFailures: 0);

        for ($i = 0; $i < 5; $i++) {
            $backoff->beforeStart('slot', 'Process', 'worker', static function (string $message) use (&$logs): void {
                $logs[] = $message;
            });
        }

        $this->assertSame([], $logs);
    }

    public function testDelayZeroTurnsTheWholeBackoffOff(): void
    {
        $logs = [];
        $backoff = $this->backoff(delay: 0, maxFailures: 1);

        for ($i = 0; $i < 5; $i++) {
            $backoff->beforeStart('slot', 'Process', 'worker', static function (string $message) use (&$logs): void {
                $logs[] = $message;
            });
        }

        $this->assertSame([], $this->sleeps);
        $this->assertSame([], $logs);
        $this->assertDirectoryDoesNotExist($this->tempDir . '/restart');
    }

    public function testStateIsSeparatePerSlot(): void
    {
        $backoff = $this->backoff(delay: 1);

        $backoff->beforeStart('slot-a', 'Process', 'a', $this->noopLog());
        $backoff->beforeStart('slot-b', 'Process', 'b', $this->noopLog());
        $this->assertSame([], $this->sleeps, 'Each slot starts fresh');

        $backoff->beforeStart('slot-a', 'Process', 'a', $this->noopLog());
        $this->assertSame([1], $this->sleeps, 'Only slot-a has one failure');
    }

    public function testDelayForFailures(): void
    {
        $backoff = $this->backoff(delay: 2, maxDelay: 10);

        $this->assertSame(0, $backoff->delayForFailures(0));
        $this->assertSame(2, $backoff->delayForFailures(1));
        $this->assertSame(4, $backoff->delayForFailures(2));
        $this->assertSame(8, $backoff->delayForFailures(3));
        $this->assertSame(10, $backoff->delayForFailures(4));
        $this->assertSame(10, $backoff->delayForFailures(100));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    #[TestWith([\SIGTERM, 1])]
    #[TestWith([\SIGUSR1, 0])]
    #[TestWith([\SIGUSR2, 0])]
    public function testASignalEndsTheWaitAndOnlyAReloadForgetsTheFailures(int $signal, int $stateFiles): void
    {
        $readyFile = $this->tempDir . '/ready';
        $descriptor = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../Fixtures/restart_backoff_signal.php', $this->tempDir, $readyFile],
            $descriptor,
            $pipes,
        );
        $this->assertIsResource($process);

        try {
            $ready = \CrazyGoat\WorkermanBundle\Util\Wait::until(
                static fn(): bool => is_file($readyFile),
                5,
            );
            $this->assertTrue($ready, 'The child did not reach the backoff wait');

            usleep(200_000);
            $pid = proc_get_status($process)['pid'];
            $this->assertGreaterThan(0, $pid);
            $status = 0;
            $stopped = \CrazyGoat\WorkermanBundle\Util\Wait::until(static function () use ($pid, $signal, &$status): bool {
                posix_kill($pid, $signal);

                return \CrazyGoat\WorkermanBundle\Util\Wait::until(
                    static function () use ($pid, &$status): bool {
                        return pcntl_waitpid($pid, $status, \WNOHANG) === $pid;
                    },
                    2,
                );
            }, 10);

            $this->assertTrue($stopped, 'The wait must react to a stop signal immediately');
            $this->assertTrue(
                pcntl_wifexited($status) ? pcntl_wexitstatus($status) === 0 : pcntl_wtermsig($status) === SIGKILL,
                'The temporary stop handler must end the child cleanly (SIGKILL on grpc hosts)',
            );
            $this->assertCount($stateFiles, glob($this->tempDir . '/restart/*.json') ?: []);
        } finally {
            if (is_resource($process)) {
                proc_terminate($process, SIGKILL);
                proc_close($process);
            }
        }
    }

    public function testFailuresThatAReloadDeletesDuringTheWaitDoNotComeBack(): void
    {
        $sleeps = [];
        $backoff = new RestartBackoff(
            runtimeDir: $this->tempDir,
            delay: 1,
            sleep: function (int $seconds) use (&$sleeps): void {
                $sleeps[] = $seconds;
                if (\count($sleeps) === 3) {
                    RestartBackoff::reset($this->tempDir);
                }
            },
            now: static fn(): int => 1_000,
        );

        for ($i = 0; $i < 5; $i++) {
            $backoff->beforeStart('slot', 'Process', 'worker', $this->noopLog());
        }

        $this->assertSame([1, 2, 4, 1], $sleeps);
    }

    public function testHealthyAfterZeroNeverWaits(): void
    {
        $backoff = $this->backoff(delay: 5, healthyAfter: 0);

        for ($i = 0; $i < 5; $i++) {
            $backoff->beforeStart('slot', 'Process', 'worker', self::noopLog());
        }

        $this->assertSame([], $this->sleeps);
    }

    public function testInterruptedWaitIsCountedAsFailure(): void
    {
        $now = 1_000;
        $killed = new RestartBackoff(
            runtimeDir: $this->tempDir,
            delay: 1,
            maxDelay: 60,
            maxFailures: 10,
            healthyAfter: 30,
            sleep: static function (int $seconds): never {
                throw new \RuntimeException('killed during the wait');
            },
            now: static function () use (&$now): int {
                return $now;
            },
        );

        $killed->beforeStart('slot', 'Process', 'worker', self::noopLog());

        try {
            $killed->beforeStart('slot', 'Process', 'worker', self::noopLog());
            $this->fail('The simulated kill must abort the wait');
        } catch (\RuntimeException $e) {
            $this->assertSame('killed during the wait', $e->getMessage());
        }

        $afterRestart = new RestartBackoff(
            runtimeDir: $this->tempDir,
            delay: 1,
            maxDelay: 60,
            maxFailures: 10,
            healthyAfter: 30,
            sleep: function (int $seconds): void {
                $this->sleeps[] = $seconds;
            },
            now: static function () use (&$now): int {
                return $now;
            },
        );
        $afterRestart->beforeStart('slot', 'Process', 'worker', self::noopLog());

        $this->assertSame([2], $this->sleeps, 'The interrupted wait must count as a fast failure');
    }

    public function testPrepareCreatesTheStateDirectory(): void
    {
        RestartBackoff::prepare($this->tempDir, null, null);

        $this->assertDirectoryExists($this->tempDir . '/restart');
    }

    public function testForgetRemovesOneSlot(): void
    {
        $backoff = $this->backoff(delay: 1);
        $backoff->beforeStart('slot', 'Process', 'worker', self::noopLog());

        $this->assertNotEmpty(glob($this->tempDir . '/restart/*.json'));

        $backoff->forget('slot');

        $this->assertSame([], glob($this->tempDir . '/restart/*.json') ?: []);
    }

    public function testResetClearsPerSlotState(): void
    {
        $backoff = $this->backoff(delay: 1);
        $backoff->beforeStart('slot-a', 'Process', 'a', self::noopLog());
        $backoff->beforeStart('slot-b', 'Process', 'b', self::noopLog());

        $this->assertNotEmpty(glob($this->tempDir . '/restart/*.json'));

        RestartBackoff::reset($this->tempDir);

        $this->assertSame([], glob($this->tempDir . '/restart/*.json') ?: []);
    }

    public function testEmptyRuntimeDirDisablesState(): void
    {
        $backoff = $this->backoff(delay: 1, runtimeDir: '');

        $backoff->beforeStart('slot', 'Process', 'worker', self::noopLog());
        $backoff->beforeStart('slot', 'Process', 'worker', self::noopLog());

        $this->assertSame([], $this->sleeps);
        $this->assertNull(RestartBackoff::prepare('', null, null));
    }

    public function testRootGivesTheStateDirectoryToTheWorkerUser(): void
    {
        $this->requireRoot();

        $this->assertNull(RestartBackoff::prepare($this->tempDir, 'nobody', null));

        clearstatcache();
        $this->assertSame($this->nobody(), fileowner($this->tempDir . '/restart'));
        $this->assertSame(0755, fileperms($this->tempDir) & 0777);
    }

    #[TestWith([0700, 0711])]
    #[TestWith([0755, 0755])]
    #[TestWith([0750, 0751])]
    public function testRootOnlyAddsTheSearchPermissionToTheRuntimeDirectory(int $before, int $after): void
    {
        $this->requireRoot();
        chmod($this->tempDir, $before);

        RestartBackoff::prepare($this->tempDir, 'nobody', null);

        clearstatcache();
        $this->assertSame($after, fileperms($this->tempDir) & 0777);
    }

    /**
     * @return iterable<string, array{string, ?string, int, ?string, ?string, bool}>
     */
    public static function stateDirectoryOwners(): iterable
    {
        yield 'root directory, new, no user' => ['root', null, 0700, null, null, true];
        yield 'root directory, of root, no user' => ['root', 'root', 0700, null, null, true];
        yield 'root directory, of nobody, no user' => ['root', 'nobody', 0700, null, null, false];
        yield 'root directory, of nobody, user root' => ['root', 'nobody', 0700, 'root', null, true];
        yield 'root directory, of nobody, only group' => ['root', 'nobody', 0700, null, 'nogroup', false];
        yield 'root directory, open to all, no user' => ['root', 'root', 0777, null, null, false];
        yield 'root directory, new, nobody' => ['root', null, 0700, 'nobody', null, true];
        yield 'root directory, of root, nobody' => ['root', 'root', 0700, 'nobody', null, true];
        yield 'root directory, of daemon, nobody' => ['root', 'daemon', 0700, 'nobody', null, true];
        yield 'root directory, not writable, nobody' => ['root', 'nobody', 0500, 'nobody', null, true];
        yield 'nobody directory, new, nobody' => ['nobody', null, 0700, 'nobody', null, true];
        yield 'nobody directory, of nobody, nobody' => ['nobody', 'nobody', 0700, 'nobody', null, true];
        yield 'nobody directory, not writable, nobody' => ['nobody', 'nobody', 0500, 'nobody', null, true];
        yield 'nobody directory, of root, nobody' => ['nobody', 'root', 0700, 'nobody', null, false];
        yield 'nobody directory, of daemon, nobody' => ['nobody', 'daemon', 0700, 'nobody', null, false];
        yield 'nobody directory, new, no user' => ['nobody', null, 0700, null, null, false];
        yield 'nobody directory, of root, no user' => ['nobody', 'root', 0700, null, null, false];
        yield 'nobody directory, of nobody, user root' => ['nobody', 'nobody', 0700, 'root', null, false];
        yield 'daemon directory, new, nobody' => ['daemon', null, 0700, 'nobody', null, false];
        yield 'daemon directory, of nobody, nobody' => ['daemon', 'nobody', 0700, 'nobody', null, true];
    }

    #[DataProvider('stateDirectoryOwners')]
    public function testRootGetsTheRestartDelayOrAWarning(string $owner, ?string $stateOwner, int $mode, ?string $user, ?string $group, bool $works): void
    {
        $this->requireRoot();
        chown($this->tempDir, $owner);
        if ($stateOwner !== null) {
            mkdir($this->tempDir . '/restart');
            chmod($this->tempDir . '/restart', $mode);
            chown($this->tempDir . '/restart', $stateOwner);
        }

        $warning = RestartBackoff::prepare($this->tempDir, $user, $group);

        $this->assertSame($works, $warning === null, (string) $warning);
        $this->assertSame($works, $this->delayWorksFor($user ?? 'root', $this->tempDir));
    }

    #[TestWith(['root', 0777, 'nobody'])]
    #[TestWith(['root', 0777, 'root'])]
    #[TestWith(['nobody', 0755, 'root'])]
    #[TestWith(['root', 0700, 'daemon'])]
    public function testRootClosesAnExistingStateDirectoryToOtherUsers(string $parent, int $mode, string $owner): void
    {
        $this->requireRoot();
        chown($this->tempDir, $parent);
        $state = $this->tempDir . '/restart';
        mkdir($state);
        file_put_contents($state . '/planted.json', '{}');
        chmod($state, $mode);
        chown($state, $parent === 'nobody' ? 'nobody' : $owner);

        $this->assertNull(RestartBackoff::prepare($this->tempDir, 'nobody', null));

        clearstatcache();
        $this->assertSame(0700, fileperms($state) & 07777);
        $this->assertSame($mode !== 0777 && $owner !== 'daemon', is_file($state . '/planted.json'));
    }

    public function testRootWarnsWhenTheWorkerUserCannotReachTheStateDirectory(): void
    {
        $this->requireRoot();
        mkdir($this->tempDir . '/closed', 0700);
        chmod($this->tempDir . '/closed', 0700);
        mkdir($this->tempDir . '/closed/run', 0755);

        $this->assertNotNull(RestartBackoff::prepare($this->tempDir . '/closed/run', 'nobody', null));
        $this->assertFalse($this->delayWorksFor('nobody', $this->tempDir . '/closed/run'));
    }

    public function testAStartWithoutRootWarnsWhenItCannotWriteTheStateDirectory(): void
    {
        if (!\function_exists('posix_geteuid') || posix_geteuid() === 0) {
            self::markTestSkipped('Needs a user other than root.');
        }

        mkdir($this->tempDir . '/restart', 0700);
        chmod($this->tempDir . '/restart', 0500);

        try {
            $this->assertNotNull(RestartBackoff::prepare($this->tempDir, null, null));
        } finally {
            chmod($this->tempDir . '/restart', 0700);
        }
    }

    private function delayWorksFor(string $user, string $runtimeDir): bool
    {
        $account = posix_getpwnam($user);
        $this->assertNotFalse($account);
        $pid = pcntl_fork();
        if ($pid === 0) {
            set_error_handler(null);
            if ($account['uid'] !== 0) {
                posix_setgid($account['gid']);
                posix_setuid($account['uid']);
            }
            $backoff = $this->backoff(delay: 1, runtimeDir: $runtimeDir);
            $backoff->beforeStart('slot', 'Process', 'worker', self::noopLog());
            $backoff->beforeStart('slot', 'Process', 'worker', self::noopLog());
            pcntl_signal(\SIGTERM, \SIG_DFL);
            posix_kill(posix_getpid(), $this->sleeps === [] ? \SIGTERM : \SIGKILL);
            exit(1);
        }

        $status = 0;
        pcntl_waitpid($pid, $status);
        $this->assertTrue(pcntl_wifsignaled($status));

        return pcntl_wtermsig($status) === \SIGKILL;
    }

    public function testRootUsesAStateDirectoryInADirectoryOfTheWorkerUser(): void
    {
        $this->requireRoot();
        chown($this->tempDir, 'nobody');

        $this->assertNull(RestartBackoff::prepare($this->tempDir, 'nobody', null));
        clearstatcache();
        $this->assertSame($this->nobody(), fileowner($this->tempDir . '/restart'));

        file_put_contents($this->tempDir . '/restart/slot.json', '{}');
        RestartBackoff::reset($this->tempDir);

        $this->assertFileDoesNotExist($this->tempDir . '/restart/slot.json');
    }

    public function testRootLeavesTheTargetOfALinkedStateDirectory(): void
    {
        $this->requireRoot();
        $target = $this->tempDir . '/target';
        mkdir($target, 0755);
        file_put_contents($target . '/file', 'data');
        mkdir($this->tempDir . '/run', 0755);
        symlink($target, $this->tempDir . '/run/restart');

        foreach (['root', 'nobody'] as $owner) {
            chown($this->tempDir . '/run', $owner);

            $this->assertNotNull(RestartBackoff::prepare($this->tempDir . '/run', 'nobody', 'nogroup'));
            RestartBackoff::reset($this->tempDir . '/run');
            $this->backoff(delay: 1, runtimeDir: $this->tempDir . '/run')->beforeStart('slot', 'Process', 'worker', self::noopLog());

            clearstatcache();
            $this->assertSame(0, fileowner($target));
            $this->assertSame(['.', '..', 'file'], scandir($target));
        }
    }

    public function testRootDoesNotFollowALinkOfAnotherUserToARootDirectory(): void
    {
        $this->requireRoot();
        $target = $this->tempDir . '/target';
        mkdir($target, 0755);
        mkdir($this->tempDir . '/var', 0755);
        chmod($target, 0755);
        symlink($target, $this->tempDir . '/var/run');
        lchown($this->tempDir . '/var/run', 'nobody');
        chown($this->tempDir . '/var', 'nobody');

        $this->assertNotNull(RestartBackoff::prepare($this->tempDir . '/var/run', 'nobody', null));

        clearstatcache();
        $this->assertDirectoryDoesNotExist($target . '/restart');
        $this->assertSame(0755, fileperms($target) & 0777);
    }

    public function testRootWorkerKeepsNoStateInADirectoryOfAnotherUser(): void
    {
        $this->requireRoot();
        chown($this->tempDir, 'nobody');

        $this->assertNotNull(RestartBackoff::prepare($this->tempDir, null, null));
        $backoff = $this->backoff(delay: 1);
        $backoff->beforeStart('slot', 'Process', 'worker', self::noopLog());
        $backoff->beforeStart('slot', 'Process', 'worker', self::noopLog());

        $this->assertSame([], $this->sleeps);
        $this->assertDirectoryDoesNotExist($this->tempDir . '/restart');
    }

    private function requireRoot(): void
    {
        if (!\function_exists('posix_geteuid') || posix_geteuid() !== 0 || posix_getpwnam('nobody') === false) {
            self::markTestSkipped('Needs root and the user "nobody".');
        }

        chmod($this->tempDir, 0755);
    }

    private function nobody(): int
    {
        $account = posix_getpwnam('nobody');
        $this->assertNotFalse($account);

        return $account['uid'];
    }

    public function testRestoreUsesTheActiveEventLoop(): void
    {
        $event = $this->createMock(\Workerman\Events\EventInterface::class);
        $event->expects($this->exactly(7))->method('offSignal');
        $event->expects($this->exactly(7))->method('onSignal');

        $previousEvent = Worker::$globalEvent;
        Worker::$globalEvent = $event;

        try {
            $backoff = $this->backoff(delay: 1);
            $method = new \ReflectionMethod(RestartBackoff::class, 'restoreSignalHandlers');
            $method->invoke($backoff, [SIGINT, SIGTERM, SIGHUP, SIGTSTP, SIGQUIT, SIGUSR1, SIGUSR2], []);
        } finally {
            Worker::$globalEvent = $previousEvent;
        }
    }

    private function backoff(
        int $delay = 1,
        int $maxDelay = 60,
        int $maxFailures = 10,
        int $healthyAfter = 30,
        ?string $runtimeDir = null,
    ): RestartBackoff {
        return new RestartBackoff(
            runtimeDir: $runtimeDir ?? $this->tempDir,
            delay: $delay,
            maxDelay: $maxDelay,
            maxFailures: $maxFailures,
            healthyAfter: $healthyAfter,
            sleep: function (int $seconds): void {
                $this->sleeps[] = $seconds;
                $this->now += $seconds;
            },
            now: fn(): int => $this->now,
        );
    }

    private function noopLog(): \Closure
    {
        return static function (string $message): void {
        };
    }
}
