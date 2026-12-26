<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Worker\WorkerAccount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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
        self::assertFalse(WorkerAccount::isApplied('root', $this->groupOfNobody()));
    }

    public function testRootRefusesAWorkerWhoseRealGroupDiffers(): void
    {
        $this->requireRoot();
        $group = $this->groupOfNobody();
        $previous = posix_getegid();
        $info = posix_getgrnam($group);
        self::assertNotFalse($info);

        try {
            self::assertTrue(posix_setegid($info['gid']));
            self::assertFalse(WorkerAccount::isApplied('root', $group));
        } finally {
            posix_setegid($previous);
        }
    }

    public function testRootRefusesAnAccountThatTheProcessCannotSwitchTo(): void
    {
        $this->requireRoot();
        $nobody = posix_getpwnam('nobody');
        self::assertNotFalse($nobody);
        $canSwitch = new \ReflectionMethod(WorkerAccount::class, 'canSwitch');

        try {
            self::assertTrue(posix_seteuid($nobody['uid']));
            $result = $canSwitch->invoke(null, ['name' => 'root', 'uid' => 0, 'gid' => $nobody['gid']]);
        } finally {
            posix_seteuid(0);
        }

        self::assertFalse($result);
    }

    #[TestWith(['nobody', '', 'not as user "nobody"'])]
    #[TestWith(['root', 'nogroup', 'not as user "root" and group "nogroup"'])]
    public function testRootStopsAWorkerThatDidNotSwitch(string $user, string $group, string $message): void
    {
        $this->requireRoot();
        $worker = (new \ReflectionClass(Worker::class))->newInstanceWithoutConstructor();
        $worker->user = $user;
        $worker->group = $group;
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
            self::assertStringContainsString($message, (string) file_get_contents($ran . '.log'));
        } finally {
            [Worker::$logFile, Worker::$daemonize] = [$logFile, $daemonize];
            @unlink($ran);
            @unlink($ran . '.log');
        }
    }

    private function groupOfNobody(): string
    {
        $account = posix_getpwnam('nobody');
        self::assertNotFalse($account);
        $group = posix_getgrgid($account['gid']);
        self::assertNotFalse($group);

        return $group['name'];
    }

    private function requireRoot(): void
    {
        if (posix_geteuid() !== 0 || posix_getpwnam('nobody') === false) {
            self::markTestSkipped('Needs root and the user "nobody".');
        }
    }
}
