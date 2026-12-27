<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use CrazyGoat\WorkermanBundle\Worker\StartReport;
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
            if ($other === null) {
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
}
