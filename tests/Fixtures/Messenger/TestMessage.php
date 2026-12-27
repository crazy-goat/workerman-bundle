<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\Messenger;

final readonly class TestMessage
{
    public function __construct(
        public string $text,
        public int $milliseconds = 0,
        public bool $fail = false,
    ) {
    }
}
