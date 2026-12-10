<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

final readonly class PsOutputLine
{
    public function __construct(
        public ?string $value,
        public bool $hardFailure,
    ) {
    }
}
