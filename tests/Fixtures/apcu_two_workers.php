<?php

declare(strict_types=1);

use Workerman\Timer;
use Workerman\Worker;

require __DIR__ . '/../../vendor/autoload.php';

/** @var list<string> $argv */
$dir = $argv[1];
$argv = [$argv[0], 'start'];

Worker::$pidFile = $dir . '/workerman.pid';
Worker::$logFile = $dir . '/workerman.log';
Worker::$stdoutFile = $dir . '/stdout.log';

$worker = new Worker();
$worker->count = 2;
$worker->onWorkerStart = static function (Worker $worker) use ($dir): void {
    $report = static function (int $value) use ($worker, $dir): void {
        file_put_contents($dir . '/result', sprintf("%d %d %d\n", $worker->id, getmypid(), $value), FILE_APPEND | LOCK_EX);
    };

    if ($worker->id === 0) {
        apcu_add('wmb1012', getmypid());
    }

    $timer = 0;
    $timer = Timer::add(0.02, static function () use (&$timer, $report): void {
        $value = apcu_fetch('wmb1012');
        if (is_int($value)) {
            Timer::del($timer);
            $report($value);
        }
    });
};

Worker::runAll();
