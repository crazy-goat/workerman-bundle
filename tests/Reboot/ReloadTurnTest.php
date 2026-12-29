<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Reboot;

use CrazyGoat\WorkermanBundle\Reboot\ReloadTurn;
use CrazyGoat\WorkermanBundle\Reboot\Strategy\MaxJobsRebootStrategy;
use CrazyGoat\WorkermanBundle\Reboot\TimedReload;
use CrazyGoat\WorkermanBundle\Worker\RestartBackoff;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Workerman\Worker;

#[CoversClass(ReloadTurn::class)]
final class ReloadTurnTest extends TestCase
{
    private string $dir = '';

    private float $now = 100.0;

    private string $logFile = '';

    protected function setUp(): void
    {
        if (!\function_exists('posix_geteuid')) {
            self::markTestSkipped('posix is required.');
        }

        $this->dir = sys_get_temp_dir() . '/wmb1359-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        $this->logFile = Worker::$logFile;
        Worker::$logFile = $this->dir . '/workerman.log';
    }

    protected function tearDown(): void
    {
        Worker::$logFile = $this->logFile;
        ReloadTurn::join($this->worker(), $this->state(), 'none');
        (new Filesystem())->remove($this->dir);
    }

    public function testOnlyOneWorkerHasTheTurnUntilItsReplacementIsReady(): void
    {
        $first = $this->turn(0);
        $second = $this->turn(1);

        self::assertTrue($first->acquire());
        self::assertTrue($first->acquire());
        self::assertFalse($second->acquire());

        $second->release();
        self::assertFalse($second->acquire());

        $this->turn(0)->release();
        self::assertTrue($second->acquire());
    }

    public function testAfterTheLimitOnlyOneOfTheWaitingWorkersGetsTheTurn(): void
    {
        self::assertTrue($this->turn(0)->acquire());
        $second = $this->turn(1);
        $third = $this->turn(2);
        self::assertFalse($second->acquire());
        self::assertFalse($third->acquire());

        $this->now += 29.0;
        self::assertFalse($second->acquire());
        self::assertFalse($third->acquire());

        self::assertTrue($this->turn(0)->acquire(), 'The holder keeps its turn and does not extend it');

        $this->now += 1.0;
        self::assertTrue($second->acquire());
        self::assertFalse($third->acquire());

        $this->now += 30.0;
        self::assertTrue($third->acquire());
    }

    public function testAServerReloadKeepsTheTurnAndAStartDeletesIt(): void
    {
        self::assertTrue($this->turn(0)->acquire());

        RestartBackoff::resetFailures($this->dir);
        self::assertFalse($this->turn(1)->acquire());

        RestartBackoff::reset($this->dir);
        self::assertTrue($this->turn(1)->acquire());
    }

    public function testTheReplacementOfTheHolderGivesTheTurnBackAfterAServerReload(): void
    {
        self::assertTrue($this->turn(0)->acquire());
        RestartBackoff::resetFailures($this->dir);
        $replacement = $this->worker();
        $replacement->id = 0;
        $replacement->reusePort = true;
        $replacement->count = 2;

        ReloadTurn::join($replacement, $this->state(), 'server');

        self::assertTrue($this->turn(1)->acquire());
    }

    public function testALinkAtTheTurnFileIsNotOpened(): void
    {
        self::assertTrue($this->turn(0)->acquire());
        $path = (glob($this->dir . '/restart/*.lock') ?: [])[0];
        $victim = $this->dir . '/victim';
        file_put_contents($victim, 'keep this text');

        foreach (['symlink', 'link'] as $link) {
            unlink($path);
            self::assertTrue($link($victim, $path));

            self::assertTrue($this->turn(1)->acquire(), 'A worker that cannot use the file does not wait');
            $this->turn(1)->release();
            self::assertSame('keep this text', file_get_contents($victim));
        }

        unlink($path);
        symlink($this->dir . '/absent', $path);
        self::assertTrue($this->turn(1)->acquire());
        self::assertFileDoesNotExist($this->dir . '/absent');
    }

    public function testEachServerHasItsOwnTurn(): void
    {
        self::assertTrue($this->turn(0)->acquire());

        self::assertTrue($this->turn(1, 'other')->acquire());
    }

    public function testAWorkerDoesNotWaitWhenTheStateCannotBeSaved(): void
    {
        $turn = new ReloadTurn(RestartBackoff::fromConfig('', []), 'server', 1);

        self::assertTrue($turn->acquire());
    }

    public function testStrategiesWaitForTheTurn(): void
    {
        $holder = new ReloadTurn($this->state(), 'server', 1);
        self::assertTrue($holder->acquire());
        $worker = $this->worker();
        $worker->reusePort = true;
        $worker->count = 2;
        ReloadTurn::join($worker, $this->state(), 'server');

        $maxRequests = new MaxJobsRebootStrategy(1);
        $reloads = 0;
        $ttl = new TimedReload(1, now: fn(): float => $this->now, reload: static function () use (&$reloads): bool {
            ++$reloads;

            return true;
        });
        $ttl->start();
        $this->now += 2.0;
        $ttl->check($worker);

        self::assertFalse($maxRequests->shouldReboot());
        self::assertSame(0, $reloads);

        $holder->release();
        $ttl->check($worker);

        self::assertTrue($maxRequests->shouldReboot());
        self::assertSame(1, $reloads);
    }

    public function testAServerWithOneSharedSocketOrOneWorkerDoesNotTakeTurns(): void
    {
        self::assertTrue((new ReloadTurn($this->state(), 'server', 1))->acquire());
        $shared = $this->worker();
        $shared->count = 2;
        $alone = $this->worker();
        $alone->reusePort = true;

        foreach ([$shared, $alone] as $worker) {
            ReloadTurn::join($worker, $this->state(), 'server');

            self::assertTrue(ReloadTurn::take());
        }
    }

    private function worker(): Worker
    {
        return (new \ReflectionClass(Worker::class))->newInstanceWithoutConstructor();
    }

    private function turn(int $worker, string $server = 'server'): ReloadTurn
    {
        return new ReloadTurn($this->state(), $server, $worker, fn(): float => $this->now);
    }

    private function state(): RestartBackoff
    {
        return RestartBackoff::fromConfig($this->dir, []);
    }
}
