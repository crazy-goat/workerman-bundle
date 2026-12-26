<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Worker\WorkerAccount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Workerman\Worker;

final class WorkerAccountTest extends TestCase
{
    public function testAStartWithoutRootAcceptsAnotherAccount(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('Needs a user other than root.');
        }

        $this->expectNotToPerformAssertions();

        WorkerAccount::assertUsable('no-such-user', 'no-such-group');
    }

    public function testAWorkerWithoutRootIsAccepted(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('Needs a user other than root.');
        }

        self::assertTrue(WorkerAccount::isApplied('root', ''));
    }

    /**
     * @return iterable<string, array{mixed, mixed, string}>
     */
    public static function unknownAccounts(): iterable
    {
        yield 'user' => ['no-such-user', null, 'no such user'];
        yield 'group of a user' => ['nobody', 'no-such-group', 'no such group'];
        yield 'group alone' => [null, 'no-such-group', 'no such group'];
        yield 'numeric string' => ['54321', null, 'no such user'];
        yield 'number' => [54321, null, 'no such user'];
    }

    #[DataProvider('unknownAccounts')]
    public function testRootRefusesAnUnknownAccount(mixed $user, mixed $group, string $message): void
    {
        $this->requireRoot();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        WorkerAccount::assertUsable($user, $group);
    }

    public function testRootAcceptsAccountsThatItCanSwitchTo(): void
    {
        $this->requireRoot();
        $this->expectNotToPerformAssertions();

        WorkerAccount::assertUsable('nobody', null);
        WorkerAccount::assertUsable('root', null);
        WorkerAccount::assertUsable(null, 'root');
        WorkerAccount::assertUsable(null, null);
    }

    public function testRootKnowsWhichAccountAWorkerHas(): void
    {
        $this->requireRoot();

        self::assertTrue(WorkerAccount::isApplied('', ''));
        self::assertTrue(WorkerAccount::isApplied('root', 'root'));
        self::assertFalse(WorkerAccount::isApplied('nobody', ''));
        self::assertFalse(WorkerAccount::isApplied('no-such-user', ''));
    }

    public function testRootStopsAWorkerThatDidNotSwitch(): void
    {
        $this->requireRoot();
        $worker = (new \ReflectionClass(Worker::class))->newInstanceWithoutConstructor();
        $worker->user = 'nobody';
        $ran = tempnam(sys_get_temp_dir(), 'account');
        self::assertIsString($ran);
        [$logFile, $daemonize] = [Worker::$logFile, Worker::$daemonize];
        Worker::$logFile = $ran . '.log';
        Worker::$daemonize = true;

        try {
            $pid = pcntl_fork();
            if ($pid === 0) {
                WorkerAccount::assertApplied($worker);
                file_put_contents($ran, 'application code');
                posix_kill(posix_getpid(), \SIGKILL);
            }
            pcntl_waitpid($pid, $status);

            self::assertSame('', file_get_contents($ran));
            self::assertStringContainsString('not as user "nobody"', (string) file_get_contents($ran . '.log'));
        } finally {
            [Worker::$logFile, Worker::$daemonize] = [$logFile, $daemonize];
            @unlink($ran);
            @unlink($ran . '.log');
        }
    }

    private function requireRoot(): void
    {
        if (posix_geteuid() !== 0 || posix_getpwnam('nobody') === false) {
            self::markTestSkipped('Needs root and the user "nobody".');
        }
    }
}
