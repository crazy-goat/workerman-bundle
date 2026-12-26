<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

final class WarmBrokenService
{
    public function __construct()
    {
        throw new \RuntimeException('this service cannot be built');
    }
}
