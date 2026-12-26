<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Status;

use CrazyGoat\WorkermanBundle\Status\StatusParser;
use CrazyGoat\WorkermanBundle\Status\StatusReport;
use PHPUnit\Framework\TestCase;

final class StatusParserTest extends TestCase
{
    public function testSampleStatusFileGivesTheExpectedJson(): void
    {
        $snapshot = (new StatusParser())->parse($this->sample(), 100);
        self::assertNotNull($snapshot);

        $web = static fn(int $pid, int $memory, int $connections, int $sendFail, int $requests): array => [
            'pid' => $pid,
            'name' => '[Server] My web app 2',
            'listen' => 'http://0.0.0.0:8080',
            'answered' => true,
            'memory_bytes' => $memory,
            'connections' => $connections,
            'send_fail' => $sendFail,
            'timers' => 1,
            'requests' => $requests,
        ];

        self::assertSame([
            'schema_version' => 1,
            'state' => 'running',
            'message' => null,
            'master' => [
                'pid' => 100,
                'mode' => 'daemon',
                'started_at' => '2026-10-03 18:11:22',
                'workerman_version' => '5.2.2',
                'php_version' => '8.3.35',
                'load_average' => [0.82, 0.77, 0.46],
            ],
            'summary' => [
                'workers' => 4,
                'answered' => 3,
                'not_answered' => 1,
                'memory_bytes' => 6029312,
                'connections' => 3,
                'send_fail' => 1,
                'timers' => 4,
                'requests' => 42,
            ],
            'workers' => [
                $web(115, 1572864, 0, 0, 2),
                [
                    'pid' => 118,
                    'name' => '[Scheduler]',
                    'listen' => null,
                    'answered' => true,
                    'memory_bytes' => 2359296,
                    'connections' => 0,
                    'send_fail' => 0,
                    'timers' => 2,
                    'requests' => 0,
                ],
                $web(123, 2097152, 3, 1, 40),
                [
                    'pid' => 130,
                    'name' => '[Process]',
                    'listen' => null,
                    'answered' => false,
                    'memory_bytes' => null,
                    'connections' => null,
                    'send_fail' => null,
                    'timers' => null,
                    'requests' => null,
                ],
            ],
            'exits' => [
                ['name' => '[Server] My web app 2', 'status' => 0, 'count' => 4],
                ['name' => '[Server] My web app 2', 'status' => 9, 'count' => 1],
                ['name' => '[Process]', 'status' => 256, 'count' => 12],
            ],
        ], json_decode(StatusReport::running($snapshot)->toJson(), true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testAFileWithoutTheCompleteHeaderGivesNoResult(): void
    {
        $sample = $this->sample();
        $header = (int) strpos($sample, "pid\tmemory");
        $parser = new StatusParser();

        self::assertNull($parser->parse('', 100));
        self::assertNull($parser->parse(substr($sample, 0, $header), 100));
        self::assertNull($parser->parse(substr($sample, 0, $header + 40), 100));
    }

    public function testAHalfWrittenWorkerLineDoesNotCount(): void
    {
        $snapshot = (new StatusParser())->parse(substr($this->sample(), 0, -8), 100);

        self::assertNotNull($snapshot);
        self::assertSame(2, $snapshot['summary']['answered']);
    }

    private function sample(): string
    {
        return (string) file_get_contents(__DIR__ . '/../data/status.txt');
    }
}
