<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Exception\InvalidStaticRootException;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Runner;
use CrazyGoat\WorkermanBundle\Test\Fixtures\EnvDriftKernel;
use PHPUnit\Framework\TestCase;
use Workerman\Worker;

final class RunnerXSendfileRootsTest extends TestCase
{
    private string $command = '';

    protected function setUp(): void
    {
        $this->command = Worker::$command;
        Worker::$command = 'start';
    }

    protected function tearDown(): void
    {
        Worker::$command = $this->command;
    }

    public function testStartStopsOnAnUnusableRoot(): void
    {
        $this->expectException(InvalidStaticRootException::class);
        $this->expectExceptionMessage('The "x_sendfile" root "var/files" is not an absolute path.');

        $this->check(['enabled' => true, 'roots' => ['var/files']]);
    }

    public function testAUsableRootAndADisabledOptionPass(): void
    {
        $this->check(['enabled' => true, 'roots' => [__DIR__]]);
        $this->check(['enabled' => false, 'roots' => ['var/files']]);

        $this->expectNotToPerformAssertions();
    }

    /**
     * @param mixed[] $options
     */
    private function check(array $options): void
    {
        $runner = new Runner(new KernelFactory(static fn(): EnvDriftKernel => new EnvDriftKernel('test', false, __DIR__), []), 1);

        (new \ReflectionMethod(Runner::class, 'checkXSendfileRoots'))->invoke($runner, ['x_sendfile' => $options]);
    }
}
