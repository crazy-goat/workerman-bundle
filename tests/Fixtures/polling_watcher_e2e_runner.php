<?php

declare(strict_types=1);

$tempDir = $argv[1] ?? '';
$autoloadPath = $argv[2] ?? '';

if ($tempDir === '' || $autoloadPath === '' || !is_dir($tempDir)) {
    fprintf(STDERR, "Usage: php polling_watcher_e2e_runner.php <temp_dir> <autoload_path>\n");
    exit(1);
}

require $autoloadPath;

use CrazyGoat\WorkermanBundle\Reboot\FileMonitorWatcher\PollingMonitorWatcher;

$watchedFile = $tempDir . '/app.php';
file_put_contents($watchedFile, '<?php // v1');
touch($watchedFile, time() - 10);

$worker = new Workerman\Worker();
$worker->name = 'e2e-test';

$watcher = new PollingMonitorWatcher($worker, [$tempDir], ['*.php']);

$watcherClass = new ReflectionClass(PollingMonitorWatcher::class);
$lastMTimeProp = $watcherClass->getProperty('lastMTime');
$expectedBefore = time() - 5;
$lastMTimeProp->setValue($watcher, $expectedBefore);

$checkMethod = $watcherClass->getMethod('checkFileSystemChanges');
$checkMethod->invoke($watcher);

$afterMTime = $lastMTimeProp->getValue($watcher);

if ($afterMTime !== $expectedBefore) {
    fprintf(STDERR, "FAIL: lastMTime changed without file modification (was %d, now %d)\n", $expectedBefore, $afterMTime);
    exit(2);
}

exit(0);
