<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Test\App\DaemonOwner;
use CrazyGoat\WorkermanBundle\Test\CleansUpOnSignal;
use PHPUnit\Framework\TestCase;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $scenario, $log] = $argv;

$record = static function (string $line) use ($log): void {
    file_put_contents($log, $line . PHP_EOL, FILE_APPEND);
};
$claim = static fn(): bool => DaemonOwner::claim(static function () use ($record): void {
    $record('daemon stopped');
});

if ($scenario === 'child-process') {
    $record($claim() ? 'child claimed' : 'child did not claim');
    exit(0);
}

putenv(DaemonOwner::ENV);
$claim();

if ($scenario === 'children') {
    $pid = pcntl_fork();
    if ($pid === 0) {
        exit(0);
    }
    pcntl_waitpid($pid, $status);
    $record('forked child ended');

    passthru(sprintf('%s %s child-process %s', escapeshellarg(PHP_BINARY), escapeshellarg(__FILE__), escapeshellarg($log)));
    $record('owner ends');
    exit(0);
}

$test = new class ('endToEnd') extends TestCase {
    use CleansUpOnSignal;

    public ?Closure $record = null;

    public function runUntilSignal(int $signal): void
    {
        $this->cleanUpOnSignal();
        posix_kill((int) getmypid(), $signal);
        for ($i = 0; $i < 100; ++$i) {
            usleep(10_000);
        }
    }

    private function cleanUp(): void
    {
        ($this->record ?? throw new LogicException())('test server stopped');
    }
};

if ($scenario === 'signal-in-end-to-end-test') {
    $test->record = $record;
    $test->runUntilSignal((int) $argv[3]);
} else {
    posix_kill((int) getmypid(), (int) $argv[3]);
    for ($i = 0; $i < 100; ++$i) {
        usleep(10_000);
    }
}

$record('the signal did not end the process');
