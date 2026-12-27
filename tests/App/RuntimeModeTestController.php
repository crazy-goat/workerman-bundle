<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\App;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final readonly class RuntimeModeTestController
{
    public function __construct(
        #[Autowire('%kernel.runtime_mode.web%')]
        private bool $web,
        #[Autowire('%kernel.runtime_mode.worker%')]
        private mixed $worker,
    ) {
    }

    #[Route('/runtime_mode', name: 'app_runtime_mode', methods: ['GET'])]
    public function __invoke(): Response
    {
        return new Response(sprintf('web=%d worker=%d', $this->web, $this->worker));
    }
}
