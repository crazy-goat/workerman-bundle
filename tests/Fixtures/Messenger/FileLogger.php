<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\Messenger;

use Psr\Log\AbstractLogger;

final class FileLogger extends AbstractLogger
{
    public function __construct(private readonly string $file)
    {
    }

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        file_put_contents($this->file, sprintf("%s %s\n", \is_string($level) ? $level : '', $message), \FILE_APPEND | \LOCK_EX);
    }
}
