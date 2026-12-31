<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Reboot\Strategy;

use CrazyGoat\WorkermanBundle\Metrics\WorkerMetrics;

final readonly class StackRebootStrategy implements RebootStrategyInterface
{
    /**
     * @param iterable<RebootStrategyInterface> $strategies
     */
    public function __construct(private iterable $strategies)
    {
    }

    /**
     * @internal
     */
    public function with(string $id, RebootStrategyInterface $strategy): self
    {
        return new self([...$this->strategies, $id => $strategy]);
    }

    public function shouldReboot(): bool
    {
        foreach ($this->strategies as $strategy) {
            if ($strategy->shouldReboot()) {
                WorkerMetrics::stoppingFor($strategy);

                return true;
            }
        }

        return false;
    }
}
