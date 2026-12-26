<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

final readonly class WarmMarkerService
{
    public function __construct(string $dir)
    {
        file_put_contents($dir . '/events', sprintf("built %d\n", getmypid()), FILE_APPEND);
    }
}
