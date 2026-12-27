<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Worker\StartReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StartReportTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool, int, string}>
     */
    public static function reports(): iterable
    {
        yield 'started' => [StartReport::STARTED . "\n", false, 0, ''];
        yield 'failed' => ["RuntimeException: no\n", false, 1, "Workerman did not start: RuntimeException: no\n"];
        yield 'ended' => ['', true, 1, "Workerman did not start: the server process ended before it was ready. Read /log\n"];
        yield 'limit' => ['', false, 1, "The server did not report its start within 0 seconds. It can still start: run \"status\" and read /log\n"];
    }

    #[DataProvider('reports')]
    public function testTheExitCodeAndTheMessageFollowTheReport(string $sent, bool $closed, int $code, string $message): void
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pair);
        [$report, $channel] = $pair;
        fwrite($channel, $sent);
        if ($closed) {
            fclose($channel);
        }
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($errors);

        self::assertSame($code, StartReport::exitCode($report, 0.2, '/log', $errors));

        rewind($errors);
        self::assertSame($message, stream_get_contents($errors));
    }

    public function testTheReasonHoldsNoPassword(): void
    {
        $reason = StartReport::describe(new \RuntimeException("mysql://app:p@ss@db/x failed,\ndsn pgsql:host=db;password=hunter2;port=1"));

        self::assertSame('RuntimeException: mysql://***@db/x failed, dsn pgsql:host=db;password=***;port=1', $reason);
    }
}
