<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\Messenger;

final readonly class Journal
{
    public function __construct(private string $file)
    {
    }

    public function write(string $event, string $text = ''): void
    {
        file_put_contents($this->file, json_encode([
            'event' => $event,
            'text' => $text,
            'pid' => getmypid(),
            'parent' => posix_getppid(),
        ], \JSON_THROW_ON_ERROR) . "\n", \FILE_APPEND | \LOCK_EX);
    }
}
