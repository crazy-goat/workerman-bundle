<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Status;

/**
 * @internal
 * @phpstan-type Master array{pid: int, mode: string|null, started_at: string|null, workerman_version: string|null, php_version: string|null, load_average: list<float>|null}
 * @phpstan-type Summary array{workers: int, answered: int, not_answered: int, memory_bytes: int, connections: int, send_fail: int, timers: int, requests: int}
 * @phpstan-type WorkerRow array{pid: int, name: string, listen: string|null, answered: bool, memory_bytes: int|null, connections: int|null, send_fail: int|null, timers: int|null, requests: int|null}
 * @phpstan-type ExitRow array{name: string, status: int, count: int}
 * @phpstan-type Snapshot array{master: Master, summary: Summary, workers: list<WorkerRow>, exits: list<ExitRow>}
 */
final class StatusParser
{
    private const TABLE_HEADER = '/^pid\tmemory\s.*\bstatus$/';

    private const WORKER_LINE = '/^(\d+)\t *([\d.]+)M\s.*\s(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*$/';

    private const EXIT_LINE = '/^(.+?)\s+\S+\s+(\d+)\s+(\d+)\s*$/';

    /**
     * @return Snapshot|null
     */
    public function parse(string $content, int $masterPid): ?array
    {
        $lines = \explode("\n", $content);
        \array_pop($lines);

        $header = $this->findLine(self::TABLE_HEADER, $lines);
        $processes = isset($lines[0]) ? @\unserialize($lines[0], ['allowed_classes' => false]) : false;
        if ($header === null || !\is_array($processes)) {
            return null;
        }

        $head = \array_slice($lines, 1, $header - 1);
        $workers = $this->workers($processes, \array_slice($lines, $header + 1));

        return [
            'master' => $this->master($head, $masterPid),
            'summary' => $this->summary($workers),
            'workers' => $workers,
            'exits' => $this->exits($head),
        ];
    }

    /**
     * @param list<string> $lines
     */
    private function findLine(string $pattern, array $lines): ?int
    {
        foreach ($lines as $index => $line) {
            if (\preg_match($pattern, $line) === 1) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param list<string> $head
     * @return Master
     */
    private function master(array $head, int $masterPid): array
    {
        $text = \implode("\n", $head);
        $find = static fn(string $pattern): ?string => \preg_match($pattern, $text, $match) === 1 ? $match[1] : null;

        $mode = $find('/^Start worker in (DAEMON|DEBUG) mode\.$/m');
        $load = $find('/load average: ([\d., ]+)$/m');

        return [
            'pid' => $masterPid,
            'mode' => match ($mode) {
                'DAEMON' => 'daemon',
                'DEBUG' => 'foreground',
                default => null,
            },
            'started_at' => $find('/^start time:(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)/m'),
            'workerman_version' => $find('/^Workerman\/(\S+)/m'),
            'php_version' => $find('/\sPHP\/(\S+)/'),
            'load_average' => $load === null ? null : \array_map(floatval(...), \explode(', ', $load)),
        ];
    }

    /**
     * @param mixed[] $processes
     * @param list<string> $lines
     * @return list<WorkerRow>
     */
    private function workers(array $processes, array $lines): array
    {
        $answers = [];
        foreach ($lines as $line) {
            if (\preg_match(self::WORKER_LINE, $line, $match) === 1) {
                $answers[(int) $match[1]] = $match;
            }
        }

        \ksort($processes, \SORT_NUMERIC);
        $workers = [];
        foreach ($processes as $pid => $process) {
            $listen = \is_array($process) ? (string) ($process['listen'] ?? '') : '';
            $answer = $answers[$pid] ?? null;
            $number = static fn(int $group): ?int => $answer === null ? null : (int) $answer[$group];

            $workers[] = [
                'pid' => (int) $pid,
                'name' => \is_array($process) ? (string) ($process['name'] ?? '') : '',
                'listen' => $listen === '' || $listen === 'none' ? null : $listen,
                'answered' => $answer !== null,
                'memory_bytes' => $answer === null ? null : (int) \round((float) $answer[2] * 1024 * 1024),
                'connections' => $number(3),
                'send_fail' => $number(4),
                'timers' => $number(5),
                'requests' => $number(6),
            ];
        }

        return $workers;
    }

    /**
     * @param list<WorkerRow> $workers
     * @return Summary
     */
    private function summary(array $workers): array
    {
        $answered = \count(\array_filter(\array_column($workers, 'answered')));
        $sum = static fn(string $key): int => (int) \array_sum(\array_column($workers, $key));

        return [
            'workers' => \count($workers),
            'answered' => $answered,
            'not_answered' => \count($workers) - $answered,
            'memory_bytes' => $sum('memory_bytes'),
            'connections' => $sum('connections'),
            'send_fail' => $sum('send_fail'),
            'timers' => $sum('timers'),
            'requests' => $sum('requests'),
        ];
    }

    /**
     * @param list<string> $head
     * @return list<ExitRow>
     */
    private function exits(array $head): array
    {
        $table = $this->findLine('/^name\s+event-loop\s+exit_status\s+exit_count$/', $head);
        if ($table === null) {
            return [];
        }

        $exits = [];
        foreach (\array_slice($head, $table + 1) as $line) {
            if (\preg_match(self::EXIT_LINE, $line, $match) === 1 && $match[3] !== '0') {
                $exits[] = ['name' => $match[1], 'status' => (int) $match[2], 'count' => (int) $match[3]];
            }
        }

        return $exits;
    }
}
