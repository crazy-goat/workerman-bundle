<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Supervisor\EventLoopProcess;
use Workerman\Worker;

/** @var list<string> $argv */

require __DIR__ . '/../../vendor/autoload.php';

\CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage::start();

$hard = ($argv[1] ?? '') === 'hard';
$reported = tempnam(__DIR__ . '/../../var', 'event-loop-exit-');
assert(is_string($reported));

$pid = pcntl_fork();
if ($pid === 0) {
    Worker::$logFile = '/dev/null';
    $worker = new Worker();
    EventLoopProcess::attach(
        $worker,
        static function (Throwable $error) use ($reported): void {
            file_put_contents($reported, $error->getMessage());
        },
        $hard,
    );
    Worker::stopAll(250, new RuntimeException('from a callback'));

    exit(3);
}

pcntl_waitpid($pid, $status);
$message = file_get_contents($reported);
unlink($reported);

$ended = $hard
    ? pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL
    : pcntl_wifexited($status) && pcntl_wexitstatus($status) === 250;

echo $ended && $message === 'from a callback' ? 'PASS' : sprintf('FAIL: status %d, report "%s"', $status, $message);
