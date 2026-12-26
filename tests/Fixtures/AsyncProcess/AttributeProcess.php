<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\AsyncProcess;

use CrazyGoat\WorkermanBundle\Attribute\AsProcess;
use Workerman\Timer;
use Workerman\Worker;

#[AsProcess(name: 'attribute', async: true)]
final readonly class AttributeProcess
{
    public function __construct(private Journal $journal)
    {
    }

    public function __invoke(Worker $worker): void
    {
        $this->journal->write('start', $worker->name);
        Timer::add(0.02, fn() => $this->journal->write('tick'));
    }
}
