<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Worker\ConnectionLimit;
use CrazyGoat\WorkermanBundle\Worker\ServerWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\KernelInterface;
use Workerman\Connection\TcpConnection;
use Workerman\Events\Select;
use Workerman\Worker;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1002
 */
final class ConnectionLimitTest extends TestCase
{
    private Worker $worker;

    private mixed $previousEvent;

    protected function setUp(): void
    {
        $property = new \ReflectionProperty(Worker::class, 'globalEvent');
        $this->previousEvent = $property->getValue();
        $property->setValue(null, new Select());

        $this->worker = new Worker('tcp://127.0.0.1:0');
        $this->worker->listen();
    }

    protected function tearDown(): void
    {
        $this->worker->connections = [];
        $this->worker->unlisten();
        (new \ReflectionProperty(Worker::class, 'globalEvent'))->setValue(null, $this->previousEvent);
    }

    public function testAcceptPausesAtTheLimitAndResumesBelowIt(): void
    {
        $limit = $this->limit(2);

        $first = $this->open(1);
        $limit->connectionOpened();
        self::assertFalse($this->isPaused());

        $this->open(2);
        $limit->connectionOpened();
        self::assertTrue($this->isPaused());

        $limit->connectionClosed($first);
        self::assertFalse($this->isPaused());
    }

    public function testACloseAboveTheLimitDoesNotResume(): void
    {
        $limit = $this->limit(1);
        $first = $this->open(1);
        $this->open(2);
        $limit->connectionOpened();

        $limit->connectionClosed($first);

        self::assertTrue($this->isPaused());
    }

    public function testRecheckRecoversWhenTheCloseCallbackWasLost(): void
    {
        $limit = $this->limit(1);
        $this->open(1);
        $limit->connectionOpened();

        $limit->recheck();
        self::assertTrue($this->isPaused());

        unset($this->worker->connections[1]);
        $limit->recheck();
        self::assertFalse($this->isPaused());
    }

    public function testAConnectionThatIsAlreadyRemovedIsNotSubtracted(): void
    {
        $limit = $this->limit(1);
        $first = $this->open(1);
        $this->open(2);
        $limit->connectionOpened();
        unset($this->worker->connections[1]);

        $limit->connectionClosed($first);

        self::assertTrue($this->isPaused());
    }

    public function testTheCloseCallbackOfTheServerWorkerResumesAtOnce(): void
    {
        $name = 'limit-' . \bin2hex(\random_bytes(4));
        new ServerWorker(
            new KernelFactory(static fn(): KernelInterface => throw new \LogicException('No kernel here'), []),
            null,
            null,
            ['name' => $name, 'listen' => 'http://127.0.0.1:0', 'max_connections' => 1],
        );
        $workers = \array_filter(Worker::getAllWorkers(), static fn(Worker $worker): bool => $worker->name === '[Server] ' . $name);
        $this->worker->unlisten();
        $this->worker = \array_values($workers)[0];
        $this->worker->listen();
        $connection = $this->open(1);
        self::assertNotNull($this->worker->onConnect);
        self::assertNotNull($this->worker->onClose);

        ($this->worker->onConnect)($connection);
        self::assertTrue($this->isPaused());

        ($this->worker->onClose)($connection);
        self::assertFalse($this->isPaused());
    }

    public function testAStoppedWorkerDoesNotAcceptAgain(): void
    {
        $limit = $this->limit(1);
        $connection = $this->open(1);
        $limit->connectionOpened();
        $this->worker->unlisten();

        $limit->connectionClosed($connection);
        $limit->recheck();

        self::assertTrue($this->isPaused());
    }

    public function testNoOptionMeansNoLimit(): void
    {
        self::assertNull(ConnectionLimit::fromConfig($this->worker, null, 'web'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidLimits(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'numeric string' => ['10'];
        yield 'float' => [1.5];
    }

    #[DataProvider('invalidLimits')]
    public function testAnInvalidResolvedValueFails(mixed $max): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"max_connections" option of the server "web"');

        ConnectionLimit::fromConfig($this->worker, $max, 'web');
    }

    private function limit(int $max): ConnectionLimit
    {
        $limit = ConnectionLimit::fromConfig($this->worker, $max, 'web');
        self::assertNotNull($limit);

        return $limit;
    }

    private function open(int $id): TcpConnection
    {
        $connection = (new \ReflectionClass(TcpConnection::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(TcpConnection::class, 'isSafe'))->setValue($connection, false);
        $connection->id = $id;
        $this->worker->connections[$id] = $connection;

        return $connection;
    }

    private function isPaused(): bool
    {
        return (new \ReflectionProperty(Worker::class, 'pauseAccept'))->getValue($this->worker) === true;
    }
}
