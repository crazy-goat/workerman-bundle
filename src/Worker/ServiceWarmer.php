<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use Psr\Container\ContainerInterface;
use Workerman\Worker;

/**
 * @internal
 */
final readonly class ServiceWarmer
{
    /**
     * @param list<string> $ids
     */
    public function __construct(private ContainerInterface $locator, private array $ids)
    {
    }

    public function __invoke(): void
    {
        foreach ($this->ids as $id) {
            try {
                $this->locator->get($id);
            } catch (\Throwable $e) {
                Worker::log(sprintf(
                    '[ERROR] Warm-up of service "%s" failed: %s: %s in %s:%d',
                    $id,
                    $e::class,
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine(),
                ));
            }
        }
    }
}
