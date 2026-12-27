<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\Messenger;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;

#[AsEventListener]
final readonly class HandledListener
{
    public function __construct(private Journal $journal)
    {
    }

    public function __invoke(WorkerMessageHandledEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if ($message instanceof TestMessage) {
            $this->journal->write('listener', $message->text);
        }
    }
}
