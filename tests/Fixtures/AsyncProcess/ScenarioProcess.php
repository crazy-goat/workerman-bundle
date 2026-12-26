<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\AsyncProcess;

use Workerman\Connection\AsyncTcpConnection;
use Workerman\Timer;
use Workerman\Worker;

final class ScenarioProcess
{
    /** @var resource|null */
    private $server;

    private ?AsyncTcpConnection $client = null;

    public function __construct(private readonly Journal $journal)
    {
    }

    public function timerError(Worker $worker): void
    {
        $this->start($worker);
        Timer::add(0.1, static fn() => throw new \RuntimeException('from a timer'), [], false);
    }

    public function connectionError(Worker $worker): void
    {
        $this->start($worker);
        $this->connect(static fn() => throw new \RuntimeException('from a connection'));
    }

    public function errorBeforeReturn(Worker $worker): never
    {
        $this->start($worker);
        Timer::add(0.01, fn() => $this->journal->write('tick'));

        throw new \RuntimeException('before return');
    }

    public function stopError(Worker $worker): void
    {
        $this->start($worker);
        $worker->onWorkerStop = static fn() => throw new \RuntimeException('from the stop callback');
        $this->connect(fn() => $this->journal->write('connected'));
    }

    public function connected(Worker $worker): void
    {
        $this->start($worker);
        $worker->onWorkerStop = fn() => $this->journal->write('stop');
        Timer::add(0.02, fn() => $this->journal->write('tick'));
        $this->connect(function (): void {
            $this->journal->write('connected');
        });
        \assert($this->client instanceof AsyncTcpConnection);
        $this->client->onClose = function (): void {
            $this->journal->write('closed');
            $this->client?->reconnect(1);
        };
    }

    public function failingListener(Worker $worker): void
    {
        $this->start($worker);
        $worker->onWorkerStop = fn() => $this->journal->write('stop');
        Timer::add(0.1, static fn() => throw new \RuntimeException('from a timer'), [], false);
    }

    public function slowStart(Worker $worker): void
    {
        $this->start($worker);
        $end = microtime(true) + 3;
        while (microtime(true) < $end) {
            usleep(100_000);
        }
        $this->journal->write('returned');
        $worker->onWorkerStop = fn() => $this->journal->write('stop');
    }

    public function blocks(Worker $worker): void
    {
        $this->start($worker);
        $end = microtime(true) + 60;
        while (microtime(true) < $end) {
            usleep(100_000);
        }
    }

    private function start(Worker $worker): void
    {
        $this->journal->write('start', $worker->name);
    }

    private function connect(\Closure $onConnect): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        \assert($server !== false);
        $this->server = $server;

        $this->client = new AsyncTcpConnection('tcp://' . stream_socket_get_name($this->server, false));
        $this->client->onConnect = $onConnect;
        $this->client->connect();
    }
}
