<?php

declare(strict_types=1);

[, $statusFile, $sample, $answerAfterMs] = $argv;

$lines = explode("\n", rtrim((string) file_get_contents($sample), "\n"));
$header = array_slice($lines, 0, -3);
$answers = array_slice($lines, -3);

pcntl_async_signals(true);
pcntl_signal(SIGIOT, static function () use ($statusFile, $header, $answers, $answerAfterMs): void {
    foreach ($header as $line) {
        file_put_contents($statusFile, $line . "\n", FILE_APPEND);
        usleep(2000);
    }
    foreach ($answers as $answer) {
        usleep((int) $answerAfterMs * 1000);
        file_put_contents($statusFile, $answer . "\n", FILE_APPEND);
    }
});

echo "ready\n";

$deadline = time() + 120;
while (time() < $deadline) {
    usleep(10000);
}
