<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Middleware\DoctrineConnectionMiddleware;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\Persistence\ConnectionRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Workerman\Protocols\Http\Response;

final class DoctrineConnectionMiddlewareTest extends TestCase
{
    public function testAnOpenTransactionNeverReachesTheNextRequest(): void
    {
        $first = $this->sqlite();
        $second = $this->sqlite();
        $first->executeStatement('CREATE TABLE item (id INTEGER)');
        $middleware = $this->middleware(['first' => $first, 'second' => $second]);

        $this->request($middleware, static function () use ($first, $second): Response {
            $first->beginTransaction();
            $first->beginTransaction();
            $first->insert('item', ['id' => 1]);
            $second->beginTransaction();

            return new Response();
        });
        $middleware->reset();

        $this->assertFalse($first->isTransactionActive());
        $this->assertFalse($second->isTransactionActive());
        $this->assertEquals(0, $first->fetchOne('SELECT COUNT(*) FROM item'));
    }

    public function testTheNextRequestRollsBackWhenNoResetCameAfterARequest(): void
    {
        $connection = $this->sqlite();
        $middleware = $this->middleware([$connection]);
        $this->request($middleware, static function () use ($connection): Response {
            $connection->beginTransaction();

            throw new \RuntimeException('request failed');
        });

        $active = null;
        $this->request($middleware, static function () use ($connection, &$active): Response {
            $active = $connection->isTransactionActive();

            return new Response();
        });

        $this->assertFalse($active);
    }

    public function testResetOutsideARequestDoesNothing(): void
    {
        $connection = $this->sqlite();
        $connection->beginTransaction();

        $this->middleware([$connection])->reset();

        $this->assertTrue($connection->isTransactionActive());
    }

    public function testADeadConnectionIsClosedBeforeTheRequest(): void
    {
        $connection = $this->connectionMock();
        $connection->method('executeQuery')->willThrowException(new \RuntimeException('server has gone away'));
        $connection->expects($this->once())->method('close');

        $this->request($this->middleware([$connection]), static fn(): Response => new Response());
    }

    public function testAFailedRollbackClosesTheConnection(): void
    {
        $connection = $this->connectionMock();
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('getTransactionNestingLevel')->willReturn(1);
        $connection->method('rollBack')->willThrowException(new \RuntimeException('server has gone away'));
        $connection->expects($this->once())->method('close');

        $middleware = $this->middleware([$connection]);
        $this->request($middleware, static fn(): Response => new Response());
        $middleware->reset();
    }

    public function testAConnectionThatIsNotOpenIsNotChecked(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isConnected')->willReturn(false);
        $connection->expects($this->never())->method('executeQuery');

        $this->request($this->middleware([$connection], 0), static fn(): Response => new Response());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function checkIntervals(): iterable
    {
        yield 'every request' => [0, 3];
        yield 'once per interval' => [3600, 1];
    }

    #[DataProvider('checkIntervals')]
    public function testTheCheckIntervalLimitsTheQueries(int $interval, int $queries): void
    {
        $connection = $this->connectionMock();
        $connection->expects($this->exactly($queries))->method('executeQuery');
        $middleware = $this->middleware([$connection], $interval);

        for ($i = 0; $i < 3; ++$i) {
            $this->request($middleware, static fn(): Response => new Response());
        }
    }

    /**
     * @return iterable<string, array{\Closure(): Response}>
     */
    public static function failedRequests(): iterable
    {
        yield 'exception' => [static fn(): Response => throw new \RuntimeException('boom')];
        yield 'server error' => [static fn(): Response => new Response(500)];
    }

    /**
     * @param \Closure(): Response $failure
     */
    #[DataProvider('failedRequests')]
    public function testTheRequestAfterAFailedOneChecksTheConnections(\Closure $failure): void
    {
        $connection = $this->connectionMock();
        $connection->expects($this->exactly(2))->method('executeQuery');
        $middleware = $this->middleware([$connection], 3600);

        $this->request($middleware, static fn(): Response => new Response());
        $this->request($middleware, $failure);
        $this->request($middleware, static fn(): Response => new Response());
        $this->request($middleware, static fn(): Response => new Response());
    }

    private function sqlite(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    private function connectionMock(): Connection&\PHPUnit\Framework\MockObject\MockObject
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isConnected')->willReturn(true);
        $connection->method('getDatabasePlatform')->willReturn(new SQLitePlatform());

        return $connection;
    }

    /**
     * @param array<array-key, Connection> $connections
     */
    private function middleware(array $connections, int $interval = 30): DoctrineConnectionMiddleware
    {
        $registry = $this->createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn($connections);

        return new DoctrineConnectionMiddleware($registry, $interval, new NullLogger());
    }

    /**
     * @param callable(): Response $controller
     */
    private function request(DoctrineConnectionMiddleware $middleware, callable $controller): void
    {
        try {
            $middleware(new Request("GET / HTTP/1.1\r\nHost: test\r\n\r\n"), $controller);
        } catch (\RuntimeException) {
        }
    }
}
