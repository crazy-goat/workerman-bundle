<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Exception;

final class KernelCreationException extends KernelException
{
    public function __construct(?string $returned = null)
    {
        parent::__construct('Error creating Kernel instance' . ($returned === null ? '' : sprintf(': the application returned "%s", not a KernelInterface', $returned)));
    }
}
