<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Runtime;
use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\StartFailureKernel;
use CrazyGoat\WorkermanBundle\Worker\MasterWorker;

$_SERVER['APP_RUNTIME'] = Runtime::class;

require_once dirname(__DIR__, 2) . '/vendor/autoload_runtime.php';

SubprocessCoverage::start();

$failsAfterTheFork = getenv('WMB_START_AFTER_FORK');
if ($failsAfterTheFork !== false) {
    new class ($failsAfterTheFork) extends MasterWorker {
        public function __construct(private readonly string $mode)
        {
            parent::__construct('text://127.0.0.1:1');
            $this->transport = 'unix';
        }

        public function listen(bool $autoAccept = true): void
        {
            if ($this->mode === 'exit') {
                exit(3);
            }

            throw new RuntimeException('listen failed after the fork');
        }
    };
}

return static fn(): StartFailureKernel => new StartFailureKernel((string) getenv('WMB_START_DIR'), (string) getenv('WMB_START_LISTEN'));
