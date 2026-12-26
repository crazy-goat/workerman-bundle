<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\State;

abstract class CountingBase
{
    protected int $count = 0;

    public function count(): int
    {
        return $this->count++;
    }
}
