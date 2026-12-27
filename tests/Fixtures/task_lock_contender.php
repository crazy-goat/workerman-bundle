<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Worker\SchedulerWorker;

require __DIR__ . '/../../vendor/autoload.php';

/** @var list<string> $argv */
[, $dir, $seconds] = $argv;
$pidFile = $dir . '/task.pid';
$scheduler = (new ReflectionClass(SchedulerWorker::class))->newInstanceWithoutConstructor();
$open = new ReflectionMethod($scheduler, 'openChildPidFile');

$runs = 0;
$overlaps = 0;
$deadline = microtime(true) + (float) $seconds;
while (microtime(true) < $deadline) {
    $handle = $open->invoke($scheduler, $pidFile);
    if (!is_resource($handle)) {
        continue;
    }

    ++$runs;
    if (@mkdir($dir . '/running')) {
        usleep(50);
        rmdir($dir . '/running');
    } else {
        ++$overlaps;
    }

    @unlink($pidFile);
    flock($handle, LOCK_UN);
    fclose($handle);
}

echo json_encode([$runs, $overlaps]);
