<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use CrazyGoat\WorkermanBundle\Worker\StartReport;

/**
 * @internal
 */
final readonly class FrontControllerRunner extends Runner
{
    public function run(): int
    {
        try {
            return parent::run();
        } catch (\Exception $e) {
            if (MasterWorker::masterPid() !== 0) {
                throw $e;
            }

            \fwrite(\STDERR, StartReport::hidePasswords($e->getMessage()) . "\n");

            return 1;
        }
    }
}
