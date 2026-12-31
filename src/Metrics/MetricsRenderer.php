<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Metrics;

/**
 * @internal
 */
final class MetricsRenderer
{
    private const METRICS = [
        'requests' => ['workerman_requests_total', 'counter', 'Requests that the worker got.'],
        'connections' => ['workerman_connections', 'gauge', 'Open connections of the worker.'],
        'memory' => ['workerman_worker_memory_bytes', 'gauge', 'Memory that PHP got from the system.'],
        'restarts' => ['workerman_worker_restarts_total', 'counter', 'Times the worker was started again, for any reason.'],
        'reloads' => ['workerman_worker_reloads_total', 'counter', 'Times the worker stopped itself or got a reload, by reason.'],
        'time' => ['workerman_worker_last_update_timestamp_seconds', 'gauge', 'When the worker saved these values. A busy worker saves later.'],
    ];

    private const REASONS = ['always', 'custom', 'exception', 'max_execution_time', 'max_requests', 'memory', 'output', 'reload', 'ttl'];

    /**
     * @param list<array{server: string, worker: int, values: array<mixed>}> $workers
     */
    public function render(array $workers): string
    {
        $text = '';
        foreach (self::METRICS as $key => [$name, $type, $help]) {
            $text .= "# HELP {$name} {$help}\n# TYPE {$name} {$type}\n";
            foreach ($workers as $worker) {
                $labels = sprintf('server="%s",worker="%d"', addcslashes($worker['server'], "\\\"\n"), $worker['worker']);
                $text .= $key === 'reloads'
                    ? $this->reloads($name, $labels, (array) ($worker['values']['reloads'] ?? []))
                    : sprintf("%s{%s} %d\n", $name, $labels, $this->value($key, $worker['values']));
            }
        }

        return $text;
    }

    /**
     * @param array<mixed> $values
     */
    private function value(string $key, array $values): int
    {
        return $key === 'restarts'
            ? max(0, (int) ($values['starts'] ?? 1) - 1)
            : (int) ($values[$key] ?? 0);
    }

    /**
     * @param array<mixed> $reloads
     */
    private function reloads(string $name, string $labels, array $reloads): string
    {
        $text = '';
        foreach (self::REASONS as $reason) {
            if (isset($reloads[$reason])) {
                $text .= sprintf("%s{%s,reason=\"%s\"} %d\n", $name, $labels, $reason, (int) $reloads[$reason]);
            }
        }

        return $text;
    }
}
