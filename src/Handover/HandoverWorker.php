<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Handover;

use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use CrazyGoat\WorkermanBundle\Worker\StartReport;
use Workerman\Worker;

/**
 * @internal
 */
final class HandoverWorker extends MasterWorker
{
    private bool $released = false;

    public function listen(bool $autoAccept = true): void
    {
        if ($this->released) {
            parent::listen($autoAccept);
        }
    }

    public function run(): void
    {
        $this->released = $this->isReleased();
        $start = $this->onWorkerStart;
        $this->onWorkerStart = function (Worker $worker) use ($start): void {
            try {
                if ($start !== null) {
                    $start($worker);
                }
            } catch (\Throwable $e) {
                Handover::report('fail ' . StartReport::describe($e));

                throw $e;
            }

            $this->listenWhenReleased(sprintf('%d:%d', spl_object_id($this), $this->id));
        };

        parent::run();
    }

    private function isReleased(): bool
    {
        $channel = Handover::channel();
        if (!\is_resource($channel)) {
            return false;
        }

        $read = [$channel];
        $write = $except = null;

        return stream_select($read, $write, $except, 0) === 1;
    }

    private function listenWhenReleased(string $slot): void
    {
        $channel = Handover::channel();
        $loop = Worker::$globalEvent;
        if ($channel === null || !$loop instanceof \Workerman\Events\EventInterface) {
            return;
        }

        if ($this->released) {
            Handover::report('listening ' . $slot);

            return;
        }

        $loop->onReadable($channel, function (mixed $channel) use ($loop, $slot): void {
            $loop->offReadable($channel);
            $this->released = true;
            try {
                $this->listen();
            } catch (\Throwable $e) {
                Handover::report(sprintf('fail %s', $e->getMessage()));

                throw $e;
            }
            Handover::report('listening ' . $slot);
        });
        Handover::report('booted ' . $slot);
    }
}
