<?php

declare(strict_types=1);

/** @var int<1, max> $argc */
/** @var list<string> $argv */

if ($argc < 3) {
    fwrite(STDERR, "Usage: php process_terminator_test.php <hard|soft|shutdown-hard|shutdown-soft|worker-hard> <code>\n");
    exit(2);
}

require __DIR__ . '/../../vendor/autoload.php';

\CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage::start();

$mode = $argv[1];
$code = (int) $argv[2];

$marker = sys_get_temp_dir() . '/wmb_terminator_' . bin2hex(random_bytes(6));

$pid = \pcntl_fork();
if ($pid === -1) {
    fwrite(STDERR, "FAIL: fork failed\n");
    exit(1);
}

if ($pid === 0) {
    if (\in_array($mode, ['hard', 'soft'], true)) {
        \CrazyGoat\WorkermanBundle\Util\ProcessTerminator::terminate($code, $mode === 'hard');
    }

    if ($mode === 'worker-hard') {
        $worker = new \CrazyGoat\WorkermanBundle\Worker\MasterWorker();
        $worker->hardExit = true;
        $worker->run();
    } else {
        \CrazyGoat\WorkermanBundle\Util\ProcessTerminator::terminateAfterShutdown($mode === 'shutdown-hard');
    }

    $forked = \pcntl_fork();
    if ($forked === 0) {
        exit(5);
    }
    \pcntl_waitpid($forked, $forkedStatus);
    file_put_contents($marker, \pcntl_wifexited($forkedStatus) ? 'fork ' . \pcntl_wexitstatus($forkedStatus) . ',' : 'fork killed,', FILE_APPEND);

    register_shutdown_function(static function () use ($marker): void {
        file_put_contents($marker, 'listener,', FILE_APPEND);
        register_shutdown_function(static fn(): int|false => file_put_contents($marker, 'nested,', FILE_APPEND));
    });

    ob_start();
    echo 'buffered,';

    exit($code);
}

\pcntl_waitpid($pid, $status);
if (!\in_array($mode, ['hard', 'soft'], true)) {
    $written = (string) @file_get_contents($marker);
    @unlink($marker);
    $expected = 'listener,nested,';
    if (!str_starts_with($written, 'fork 5,') || !str_ends_with($written, $expected)) {
        fwrite(STDERR, "FAIL: unexpected shutdown order: $written\n");
        exit(1);
    }
}

if (str_ends_with($mode, 'hard')) {
    if (!\pcntl_wifsignaled($status)) {
        fwrite(STDERR, "FAIL: expected signal death, got normal exit\n");
        exit(1);
    }
    if (\pcntl_wtermsig($status) !== \SIGKILL) {
        fwrite(STDERR, 'FAIL: expected SIGKILL, got signal ' . \pcntl_wtermsig($status) . "\n");
        exit(1);
    }
} else {
    if (!\pcntl_wifexited($status)) {
        fwrite(STDERR, "FAIL: expected normal exit, got signal death\n");
        exit(1);
    }
    if (\pcntl_wexitstatus($status) !== $code) {
        fwrite(STDERR, 'FAIL: expected exit code ' . $code . ', got ' . \pcntl_wexitstatus($status) . "\n");
        exit(1);
    }
}

fwrite(STDOUT, "PASS\n");
exit(0);
