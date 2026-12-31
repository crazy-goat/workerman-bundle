<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Metrics;

use CrazyGoat\WorkermanBundle\Handover\Handover;
use CrazyGoat\WorkermanBundle\Handover\HandoverWorker;
use CrazyGoat\WorkermanBundle\Util\SharedRecord;
use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use CrazyGoat\WorkermanBundle\Worker\WorkerAccount;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Http\Response;
use Workerman\Timer;
use Workerman\Worker;

/**
 * @internal
 * @see docs/metrics.md
 */
final class MetricsEndpoint
{
    private const IDLE_SECONDS = 10;

    private const MAX_REQUEST_BYTES = 8192;

    private const NAME = '[Metrics]';

    private static ?self $current = null;

    /** @var list<array{server: string, worker: int, record: SharedRecord}> */
    private array $records = [];

    /** @var array<int, array<mixed>> */
    private array $last = [];

    private function __construct(private readonly string $directory)
    {
    }

    /**
     * @param mixed[] $config
     * @throws \InvalidArgumentException
     */
    public static function fromConfig(mixed $config, string $directory): ?self
    {
        $metrics = \is_array($config['metrics'] ?? null) ? $config['metrics'] : [];
        if (!($metrics['enabled'] ?? false)) {
            return null;
        }

        $listen = (string) ($metrics['listen'] ?? '');
        if (!self::isAddress($listen)) {
            throw new \InvalidArgumentException(sprintf('The "metrics.listen" option must be "host:port", got "%s".', $listen));
        }

        $endpoint = new self($directory);
        $endpoint->listen($listen, $config);
        self::$current = $endpoint;

        return $endpoint;
    }

    public static function closeInChild(MasterWorker $worker): void
    {
        $reads = $worker->name === self::NAME;
        $own = $worker->metricsRecords[$worker->id] ?? null;
        foreach (self::$current->records ?? [] as ['record' => $record]) {
            if (!$reads) {
                $record->closeReader();
            }
            if ($record !== $own) {
                $record->closeWriter();
            }
        }
    }

    public static function isAddress(string $listen): bool
    {
        return preg_match('/^(\[[0-9a-fA-F:.]+\]|[^\s:\/\[\]]+):(\d{1,5})$/D', $listen, $match) === 1
            && (int) $match[2] >= 1 && (int) $match[2] <= 65535;
    }

    /**
     * @return array<int, SharedRecord>
     */
    public function recordsFor(string $server, int $processes): array
    {
        $records = [];
        for ($worker = 0; $worker < $processes; ++$worker) {
            $record = SharedRecord::create($this->directory);
            if ($record instanceof SharedRecord) {
                $records[$worker] = $record;
                $this->records[] = ['server' => $server, 'worker' => $worker, 'record' => $record];
            }
        }

        return $records;
    }

    public function answer(Request $request): Response
    {
        if ($request->path() !== '/metrics' || !\in_array($request->method(), ['GET', 'HEAD'], true)) {
            return new Response(404, ['Content-Type' => 'text/plain'], 'Not Found');
        }

        $body = $request->method() === 'HEAD' ? '' : (new MetricsRenderer())->render($this->collect());

        return new Response(200, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8'], $body);
    }

    /**
     * @return list<array{server: string, worker: int, values: array<mixed>}>
     */
    private function collect(): array
    {
        $workers = [];
        foreach ($this->records as $index => $entry) {
            $values = json_decode($entry['record']->read(WorkerMetrics::RECORD_BYTES), true);
            if (\is_array($values)) {
                $this->last[$index] = $values;
            }
            if (isset($this->last[$index])) {
                $workers[] = ['server' => $entry['server'], 'worker' => $entry['worker'], 'values' => $this->last[$index]];
            }
        }

        return $workers;
    }

    /**
     * @param mixed[] $config
     */
    private function listen(string $listen, #[\SensitiveParameter] array $config): void
    {
        $servers = (array) ($config['servers'] ?? []);
        $worker = Handover::isSuccessor() ? new HandoverWorker('http://' . $listen) : new MasterWorker('http://' . $listen);
        $worker->name = self::NAME;
        $worker->count = 1;
        $worker->user = (string) ($config['user'] ?? '');
        $worker->group = (string) ($config['group'] ?? '');
        $worker->reusePort = array_filter($servers, static fn(mixed $server): bool => !($server['reuse_port'] ?? false)) === [];
        $worker->onWorkerStart = static function (Worker $worker): void {
            WorkerAccount::assertApplied($worker);
        };
        $worker->onConnect = static function (TcpConnection $connection): void {
            $connection->maxPackageSize = self::MAX_REQUEST_BYTES;
            $timer = Timer::add(self::IDLE_SECONDS, $connection->close(...), [], false);
            $connection->onClose = static function () use ($timer): void {
                Timer::del($timer);
            };
        };
        $worker->onMessage = function (TcpConnection $connection, Request $request): void {
            $connection->close($this->answer($request));
        };
    }
}
