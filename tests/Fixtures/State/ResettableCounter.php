<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\State;

use Symfony\Contracts\Service\ResetInterface;

final class ResettableCounter extends CountingBase implements ResetInterface
{
    public function reset(): void
    {
        $this->count = 0;
    }
}
