<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\OpenTelemetry;

use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

final readonly class FileSentryTransport implements TransportInterface
{
    public function __construct(private string $dir)
    {
    }

    public function send(Event $event): Result
    {
        foreach ($event->getLogs() as $log) {
            file_put_contents($this->dir . '/sentry', sprintf("%s %d\n", $log->getBody(), getmypid()), FILE_APPEND);
        }

        return new Result(ResultStatus::success(), $event);
    }

    public function close(?int $timeout = null): Result
    {
        return new Result(ResultStatus::success());
    }
}
