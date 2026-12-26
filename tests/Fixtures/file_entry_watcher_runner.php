<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Reboot\FileMonitorWatcher\FileMonitorWatcher;
use CrazyGoat\WorkermanBundle\Reboot\FileMonitorWatcher\PollingMonitorWatcher;
use Workerman\Events\Select;
use Workerman\Worker;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $type, $dir] = $argv;

pcntl_async_signals(true);
$reloads = 0;
pcntl_signal(SIGUSR1, static function () use (&$reloads): void {
    ++$reloads;
});

file_put_contents($dir . '/.env', 'A=1');
touch($dir . '/.env', time() - 10);

$pid = pcntl_fork();
if ($pid === 0) {
    pcntl_alarm(60);
    Worker::$logFile = $dir . '/workerman.log';
    Worker::$outputStream = STDERR;
    Worker::$globalEvent = new Select();
    $sources = [$dir . '/src/', $dir . '/.env', $dir . '/.env.local', $dir . '/settings.txt'];
    $worker = new Worker();
    $watcher = $type === 'polling'
        ? new PollingMonitorWatcher($worker, $sources, ['*.php'], 1)
        : FileMonitorWatcher::create($worker, $sources, ['*.php']);
    $watcher->start();
    touch($dir . '/ready');
    Worker::$globalEvent->run();
    exit;
}

$save = static function (string $file, string $content) use ($dir): void {
    file_put_contents($dir . '/swap~', $content);
    rename($dir . '/swap~', $file);
};

$waitFor = static function (Closure $condition, float $seconds): bool {
    $end = microtime(true) + $seconds;
    while (!$condition() && microtime(true) < $end) {
        usleep(20_000);
        clearstatcache();
    }

    return $condition();
};

$steps = [
    'a file that is not named, next to a named file' => [false, static fn(): int|false => file_put_contents($dir . '/other.php', '<?php')],
    'a directory next to a named file' => [false, static function () use ($dir): void {
        mkdir($dir . '/vendor');
        usleep(200_000);
        file_put_contents($dir . '/vendor/lib.php', '<?php');
    }],
    'save of a named file' => [true, static fn() => $save($dir . '/.env', 'A=22')],
    'a change of a named file with the same size and time' => [true, static function () use ($dir): void {
        $time = (int) filemtime($dir . '/.env');
        file_put_contents($dir . '/.env', 'A=33');
        touch($dir . '/.env', $time);
    }],
    'creation of a named file' => [true, static fn() => $save($dir . '/.env.local', 'A=3')],
    'removal of a named file' => [true, static fn(): bool => unlink($dir . '/.env.local')],
    'creation of a named file outside file_pattern' => [true, static fn() => $save($dir . '/settings.txt', 'x')],
    'a file in a watched directory' => [true, static function () use ($dir): void {
        file_put_contents($dir . '/src/a.php', '<?php');
        touch($dir . '/src/a.php', time() + 5);
    }],
    'a file in a watched directory that was moved away and back' => [true, static function () use ($dir): void {
        rename($dir . '/src', $dir . '/src.old');
        rename($dir . '/src.old', $dir . '/src');
        usleep(300_000);
        file_put_contents($dir . '/src/b.php', '<?php');
        touch($dir . '/src/b.php', time() + 20);
    }],
];

$failure = $waitFor(static fn(): bool => is_file($dir . '/ready'), 10) ? null : 'the watcher did not start';
foreach ($steps as $name => [$expected, $change]) {
    if ($failure !== null) {
        break;
    }

    $before = $reloads;
    $change();
    $reloaded = $waitFor(static function () use (&$reloads, $before): bool {
        return $reloads > $before;
    }, $expected ? 10 : 1.5);

    if ($reloaded !== $expected) {
        $failure = ($expected ? 'no reload after ' : 'unwanted reload after ') . $name;
    }
}

posix_kill($pid, SIGKILL);
pcntl_waitpid($pid, $status);

if ($failure !== null) {
    fwrite(STDERR, $failure . PHP_EOL);
    exit(1);
}
