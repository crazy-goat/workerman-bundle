<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\AsyncProcess;

use CrazyGoat\WorkermanBundle\Event\ProcessErrorEvent;

final readonly class Journal
{
    public function __construct(private string $file)
    {
    }

    public function write(string $event, string $text = ''): void
    {
        file_put_contents(
            $this->file,
            json_encode(['event' => $event, 'text' => $text, 'pid' => getmypid()], \JSON_THROW_ON_ERROR) . "\n",
            \FILE_APPEND | \LOCK_EX,
        );
    }

    public function onError(ProcessErrorEvent $event): void
    {
        $this->write('error', $event->getProcessName() . ': ' . $event->getError()->getMessage());

        if ($event->getProcessName() === 'failingListener') {
            throw new \LogicException('from the listener');
        }
    }
}
