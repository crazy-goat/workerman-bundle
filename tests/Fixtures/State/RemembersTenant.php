<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\State;

trait RemembersTenant
{
    private ?string $tenant = null;

    public function remember(string $tenant): void
    {
        $this->tenant = $tenant;
    }
}
