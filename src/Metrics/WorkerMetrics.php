<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Metrics;

use CrazyGoat\WorkermanBundle\Reboot\Strategy\AlwaysRebootStrategy;
use CrazyGoat\WorkermanBundle\Reboot\Strategy\ExceptionRebootStrategy;
use CrazyGoat\WorkermanBundle\Reboot\Strategy\MaxJobsRebootStrategy;
use CrazyGoat\WorkermanBundle\Reboot\Strategy\MemoryRebootStrategy;
use CrazyGoat\WorkermanBundle\Reboot\Strategy\RebootStrategyInterface;
use CrazyGoat\WorkermanBundle\Util\SharedRecord;
use Workerman\Timer;
use Workerman\Worker;

/**
 * @internal
 * @see docs/metrics.md
 */
final class WorkerMetrics
{
    public const RECORD_BYTES = 1024;

    private const SAVE_SECONDS = 1;

    private const STRATEGY_REASONS = [
        AlwaysRebootStrategy::class => 'always',
        ExceptionRebootStrategy::class => 'exception',
        MaxJobsRebootStrategy::class => 'max_requests',
        MemoryRebootStrategy::class => 'memory',
    ];

    private static ?self $current = null;

    private int $requests;

    private readonly int $starts;

    /** @var array<string, int> */
    private array $reloads;

    private bool $stopping = false;

    private readonly int $owner;

    private function __construct(private readonly SharedRecord $record, private readonly Worker $worker)
    {
        $saved = json_decode($record->readBack(self::RECORD_BYTES), true);
        $saved = \is_array($saved) ? $saved : [];
        $this->requests = (int) ($saved['requests'] ?? 0);
        $this->starts = (int) ($saved['starts'] ?? 0) + 1;
        $this->reloads = array_map(intval(...), (array) ($saved['reloads'] ?? []));
        $this->owner = (int) getmypid();
    }

    public static function attach(SharedRecord $record, Worker $worker): void
    {
        $metrics = new self($record, $worker);
        self::$current = $metrics;

        $onMessage = $worker->onMessage;
        $worker->onMessage = static function (mixed ...$arguments) use ($metrics, $onMessage): void {
            ++$metrics->requests;
            if ($onMessage !== null) {
                $onMessage(...$arguments);
            }
        };
        $onStop = $worker->onWorkerStop;
        $worker->onWorkerStop = static function (Worker $worker) use ($metrics, $onStop): void {
            $metrics->save();
            if ($onStop !== null) {
                $onStop($worker);
            }
        };

        $metrics->save();
        Timer::add(self::SAVE_SECONDS, $metrics->save(...));
    }

    public static function stopping(string $reason): void
    {
        $metrics = self::$current;
        if (!$metrics instanceof self || $metrics->stopping) {
            return;
        }

        $metrics->stopping = true;
        $metrics->reloads[$reason] = ($metrics->reloads[$reason] ?? 0) + 1;
        $metrics->save();
    }

    public static function stoppingFor(RebootStrategyInterface $strategy): void
    {
        self::stopping(self::STRATEGY_REASONS[$strategy::class] ?? 'custom');
    }

    private function save(): void
    {
        if (getmypid() !== $this->owner) {
            return;
        }

        $this->record->write((string) json_encode([
            'requests' => $this->requests,
            'starts' => $this->starts,
            'reloads' => $this->reloads,
            'connections' => \count($this->worker->connections),
            'memory' => memory_get_usage(true),
            'time' => time(),
        ]));
    }
}
