<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use CrazyGoat\WorkermanBundle\Worker\StartReport;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Runtime\RunnerInterface;

/**
 * @internal
 */
final readonly class FrontControllerRunner extends Runner
{
    /**
     * @param \Closure(object): RunnerInterface $otherRunner
     */
    public function __construct(
        private KernelFactory $application,
        int $cacheWarmupTimeout,
        private \Closure $otherRunner,
    ) {
        parent::__construct($application, $cacheWarmupTimeout);
    }

    public function run(): int
    {
        try {
            $other = $this->application->otherApplication();
            if (!$this->isForSymfonyRuntime($other)) {
                return parent::run();
            }
        } catch (\Exception $e) {
            if (MasterWorker::masterPid() !== 0) {
                throw $e;
            }

            \fwrite(\STDERR, StartReport::hidePasswords($e->getMessage()) . "\n");

            return 1;
        }

        return ($this->otherRunner)($other)->run();
    }

    /**
     * @phpstan-assert-if-true object $application
     */
    private function isForSymfonyRuntime(?object $application): bool
    {
        return $application instanceof Application
            || $application instanceof Command
            || $application instanceof RunnerInterface
            || $application instanceof \Closure;
    }
}
