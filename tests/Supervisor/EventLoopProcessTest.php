<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Supervisor;

use CrazyGoat\WorkermanBundle\Supervisor\EventLoopProcess;
use CrazyGoat\WorkermanBundle\Test\IsolatedPhp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Workerman\Events\Select;
use Workerman\Timer;
use Workerman\Worker;

final class EventLoopProcessTest extends TestCase
{
    private const EXIT_SCRIPT = __DIR__ . '/../Fixtures/event_loop_process_exit.php';

    public function testStopRemovesAllTimers(): void
    {
        $loop = new Select();
        $event = new \ReflectionProperty(Timer::class, 'event');
        $previous = $event->getValue();
        Timer::init($loop);

        try {
            $worker = (new \ReflectionClass(Worker::class))->newInstanceWithoutConstructor();
            EventLoopProcess::attach($worker, static function (): void {
            });
            Timer::add(60.0, static function (): void {
            });
            $this->assertSame(1, $loop->getTimerCount());

            $onStop = $worker->onWorkerStop;
            $this->assertNotNull($onStop);
            $onStop($worker);

            $this->assertSame(0, $loop->getTimerCount());
        } finally {
            $event->setValue(null, $previous);
        }
    }

    public function testWorkermanStopAllStillTakesTheCodeAndTheException(): void
    {
        $parameters = (new \ReflectionMethod(Worker::class, 'stopAll'))->getParameters();

        $this->assertSame(['code', 'log'], array_map(static fn(\ReflectionParameter $p): string => $p->getName(), $parameters));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function exitModes(): iterable
    {
        yield 'without grpc: exit code 250' => ['soft'];
        yield 'with grpc: SIGKILL' => ['hard'];
    }

    #[DataProvider('exitModes')]
    public function testExceptionEndsTheProcessThroughTheProcessTerminator(string $mode): void
    {
        $process = proc_open(
            [...IsolatedPhp::command(), self::EXIT_SCRIPT, $mode],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        array_map(fclose(...), $pipes);

        $this->assertSame(0, proc_close($process), $output);
        $this->assertStringContainsString('PASS', $output);
    }
}
