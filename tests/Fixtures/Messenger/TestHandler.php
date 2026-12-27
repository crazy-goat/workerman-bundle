<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\Messenger;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\ResetInterface;

#[AsMessageHandler]
final class TestHandler implements ResetInterface
{
    private int $sinceReset = 0;

    public function __construct(
        private readonly Journal $journal,
        private readonly bool $web,
    ) {
    }

    public function __invoke(TestMessage $message): void
    {
        $this->journal->write('start', $message->text);
        $this->journal->write('state', sprintf('web=%d since_reset=%d', (int) $this->web, ++$this->sinceReset));

        $deadline = microtime(true) + $message->milliseconds / 1000;
        while (microtime(true) < $deadline) {
            usleep(20_000);
        }

        if ($message->fail) {
            throw new \RuntimeException('The handler failed on purpose.');
        }

        $this->journal->write('done', $message->text);
    }

    public function reset(): void
    {
        $this->sinceReset = 0;
    }
}
