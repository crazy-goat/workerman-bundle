<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\State;

final class TaggedCounter extends CountingBase
{
    public function clear(): void
    {
        $this->count = 0;
    }
}
