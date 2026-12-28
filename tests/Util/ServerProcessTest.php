<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Util;

use CrazyGoat\WorkermanBundle\Util\ServerProcess;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;

#[RequiresOperatingSystemFamily('Linux')]
final class ServerProcessTest extends TestCase
{
    /**
     * @param non-empty-list<string> $command
     */
    #[DataProvider('commands')]
    public function testOnlyAServerProcessIsAMaster(array $command, bool $expected): void
    {
        $process = proc_open($command, [], $pipes);
        self::assertIsResource($process);
        $pid = proc_get_status($process)['pid'];

        try {
            self::assertSame($expected, Wait::until(static fn(): bool => ServerProcess::isMaster($pid), $expected ? 10 : 1));
        } finally {
            proc_terminate($process, SIGKILL);
            proc_close($process);
        }
    }

    /**
     * @return iterable<string, array{non-empty-list<string>, bool}>
     */
    public static function commands(): iterable
    {
        yield 'title of a master' => [[PHP_BINARY, '-r', '@cli_set_process_title("WorkerMan: master process  start_file=x"); sleep(30);', 'start'], true];
        yield 'command line of a start' => [[PHP_BINARY, '-r', 'sleep(30);', 'start', '-d'], true];
        yield 'command line of a restart' => [[PHP_BINARY, '-r', 'sleep(30);', 'restart'], true];
        yield 'another PHP process' => [[PHP_BINARY, '-r', 'sleep(30);', 'WorkerMan: master process'], false];
        yield 'another program' => [['sleep', '30'], false];
    }

    public function testNoProcessIsNoMaster(): void
    {
        self::assertFalse(ServerProcess::isMaster(0));
        self::assertFalse(ServerProcess::isMaster(-1));
    }
}
