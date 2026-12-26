<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\Messenger;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class TickHandler
{
    public function __construct(private Journal $journal)
    {
    }

    public function __invoke(Tick $tick): void
    {
        $this->journal->write('tick');
    }
}
