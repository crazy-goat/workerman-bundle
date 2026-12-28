<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Handover\Handover;
use Workerman\Worker;

$launcher = getmypid();

register_shutdown_function(static function () use ($launcher): void {
    $pid = getmypid();
    if ($pid === $launcher || !class_exists(Worker::class, false) || Worker::getStatus() !== Worker::STATUS_STARTING) {
        return;
    }

    if (posix_getsid(0) !== $pid && !Handover::isSuccessor()) {
        return;
    }

    file_put_contents((string) getenv('WMB_HUNG_FILE'), $pid . "\n", FILE_APPEND);
    for (;;) {
        sleep(60);
    }
});
