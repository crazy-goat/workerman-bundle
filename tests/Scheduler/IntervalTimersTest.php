<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Scheduler;

use CrazyGoat\WorkermanBundle\Scheduler\IntervalTimers;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\PeriodicalTrigger;
use PHPUnit\Framework\TestCase;
use Workerman\Events\Select;

final class IntervalTimersTest extends TestCase
{
    public function testTheSelectLoopChecksTheClockOnEachAlarm(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix are required.');
        }

        $previous = pcntl_signal_get_handler(\SIGALRM);
        $timers = new IntervalTimers();
        $timers->armed('task', new PeriodicalTrigger(60), new \DateTimeImmutable(), 1, []);
        $checks = 0;

        try {
            $timers->watch(new Select(), static function () use (&$checks): void {
                ++$checks;
            });
            self::assertGreaterThan(0, pcntl_alarm(0));

            posix_kill(posix_getpid(), \SIGALRM);
            pcntl_signal_dispatch();

            self::assertSame(1, $checks);
            self::assertGreaterThan(0, pcntl_alarm(60));

            $timers->stopWatching();

            self::assertSame(0, pcntl_alarm(0));
            self::assertSame(\SIG_DFL, pcntl_signal_get_handler(\SIGALRM));
        } finally {
            pcntl_alarm(0);
            pcntl_signal(\SIGALRM, $previous);
        }
    }

    public function testNoAlarmWithoutAnIntervalTask(): void
    {
        if (!\extension_loaded('pcntl')) {
            self::markTestSkipped('pcntl is required.');
        }

        (new IntervalTimers())->watch(new Select(), static function (): void {
        });

        self::assertSame(0, pcntl_alarm(0));
    }
}
