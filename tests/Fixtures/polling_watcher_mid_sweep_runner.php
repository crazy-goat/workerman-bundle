<?php

declare(strict_types=1);

$tempDir = $argv[1] ?? '';
$autoloadPath = $argv[2] ?? '';
$tail = ($argv[3] ?? '') === 'tail';

if ($tempDir === '' || $autoloadPath === '' || !is_dir($tempDir)) {
    fprintf(STDERR, "Usage: php polling_watcher_mid_sweep_runner.php <temp_dir> <autoload_path>\n");
    exit(1);
}

if (function_exists('pcntl_fork') && defined('SIGUSR1')) {
    $reloadSignals = 0;
    pcntl_async_signals(true);
    pcntl_signal(SIGUSR1, static function () use (&$reloadSignals): void {
        $reloadSignals++;
    });

    $childPid = pcntl_fork();
    if ($childPid === -1) {
        fprintf(STDERR, "FAIL: Could not fork the sweep process\n");
        exit(3);
    }

    if ($childPid !== 0) {
        $status = 0;
        while (pcntl_waitpid($childPid, $status, WNOHANG) === 0) {
            pcntl_signal_dispatch();
            usleep(5000);
        }
        pcntl_signal_dispatch();

        if (!pcntl_wifexited($status)) {
            fprintf(STDERR, "FAIL: Sweep process did not exit normally\n");
            exit(3);
        }
        if (pcntl_wexitstatus($status) !== 0) {
            exit(pcntl_wexitstatus($status));
        }
        if ($reloadSignals !== 1) {
            fprintf(STDERR, "FAIL: Expected one reload signal, got %d\n", $reloadSignals);
            exit(3);
        }
        exit(0);
    }

    pcntl_signal(SIGUSR1, SIG_IGN);
}

require $autoloadPath;

use CrazyGoat\WorkermanBundle\Reboot\FileMonitorWatcher\FileMonitorWatcher;
use CrazyGoat\WorkermanBundle\Reboot\FileMonitorWatcher\PollingMonitorWatcher;

for ($i = 0; $i < 600; $i++) {
    file_put_contents($tempDir . '/file' . $i . '.php', '<?php');
}
clearstatcache();

$worker = new Workerman\Worker();
$worker->name = 'mid-sweep-test';

$watcherClass = new ReflectionClass(PollingMonitorWatcher::class);
$watcher = $watcherClass->newInstanceWithoutConstructor();

$parentClass = $watcherClass->getParentClass();
if (!$parentClass instanceof ReflectionClass) {
    fprintf(STDERR, "FAIL: Cannot get parent class reflection\n");
    exit(3);
}

$workerProp = $parentClass->getProperty('worker');
$workerProp->setValue($watcher, $worker);

$sourceDirProp = $parentClass->getProperty('sourceDir');
$sourceDirProp->setValue($watcher, [$tempDir]);

$regexProp = $parentClass->getProperty('filePatternRegex');
$compilePatterns = new ReflectionMethod(FileMonitorWatcher::class, 'compilePatterns');
$regexProp->setValue($watcher, $compilePatterns->invoke($watcher, ['*.php']));

$lastMTimeProp = $watcherClass->getProperty('lastMTime');
$initialMTime = time();
$lastMTimeProp->setValue($watcher, $initialMTime);

$watcherClass->getProperty('pollingInterval')->setValue($watcher, FileMonitorWatcher::DEFAULT_POLLING_INTERVAL);
$watcherClass->getProperty('maxFilesPerTick')->setValue($watcher, FileMonitorWatcher::DEFAULT_MAX_FILES_PER_TICK);

$checkMethod = $watcherClass->getMethod('checkFileSystemChanges');

$entries = iterator_to_array(new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($tempDir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS),
    RecursiveIteratorIterator::LEAVES_ONLY,
), false);
$target = $entries[$tail ? 599 : 0]->getPathname();
$iteratorsProp = $watcherClass->getProperty('iterators');

$checkMethod->invoke($watcher);
$iterators = $iteratorsProp->getValue($watcher);
if (empty($iterators)) {
    fprintf(STDERR, "FAIL: Sweep completed before the second tick\n");
    exit(3);
}

if ($tail) {
    $checkMethod->invoke($watcher);
}

sleep(1);
file_put_contents($target, '<?php // changed');
clearstatcache(true, $target);
$modifiedMTime = filemtime($target);
if (!is_int($modifiedMTime) || $modifiedMTime <= $initialMTime) {
    fprintf(STDERR, "FAIL: Modified file mtime (%s) must exceed initial lastMTime (%d)\n", var_export($modifiedMTime, true), $initialMTime);
    exit(3);
}

if (!$tail) {
    $checkMethod->invoke($watcher);
    if ($lastMTimeProp->getValue($watcher) !== $initialMTime) {
        fprintf(STDERR, "FAIL: Modified prefix was detected before the next sweep\n");
        exit(2);
    }
}
$iterators = $iteratorsProp->getValue($watcher);
if (!empty($iterators)) {
    fprintf(STDERR, "FAIL: Sweep did not complete after 2 ticks\n");
    exit(3);
}

$checkMethod->invoke($watcher);
if ($tail && $lastMTimeProp->getValue($watcher) !== $initialMTime) {
    fprintf(STDERR, "FAIL: Tail file was detected in the first tick\n");
    exit(2);
}
if ($lastMTimeProp->getValue($watcher) === $initialMTime) {
    $checkMethod->invoke($watcher);
}
if ($lastMTimeProp->getValue($watcher) !== $modifiedMTime) {
    fprintf(STDERR, "FAIL: Modified file was not detected during the next sweep\n");
    exit(2);
}

exit(0);
