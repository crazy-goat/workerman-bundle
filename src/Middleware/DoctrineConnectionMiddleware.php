<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Middleware;

use CrazyGoat\WorkermanBundle\Http\Request;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ConnectionRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Workerman\Protocols\Http\Response;

final class DoctrineConnectionMiddleware implements MiddlewareInterface, ResetInterface
{
    private ?float $checkedAt = null;
    private bool $lastRequestFailed = false;
    private bool $requestOpen = false;

    public function __construct(
        private readonly ConnectionRegistry $registry,
        private readonly int $checkInterval = 30,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(Request $request, callable $next): Response
    {
        $this->reset();
        $this->checkConnections();
        $this->requestOpen = true;

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $this->lastRequestFailed = true;

            throw $e;
        }

        $this->lastRequestFailed = $response->getStatusCode() >= 500;

        return $response;
    }

    public function reset(): void
    {
        if (!$this->requestOpen) {
            return;
        }

        $this->requestOpen = false;

        foreach ($this->connections() as $name => $connection) {
            if ($connection->isTransactionActive()) {
                $this->rollBack($connection, $name);
            }
        }
    }

    private function checkConnections(): void
    {
        $now = hrtime(true) / 1e9;
        if (!$this->lastRequestFailed && $this->checkedAt !== null && $now - $this->checkedAt < $this->checkInterval) {
            return;
        }

        $this->checkedAt = $now;
        $this->lastRequestFailed = false;

        foreach ($this->connections() as $name => $connection) {
            if (!$connection->isConnected()) {
                continue;
            }

            try {
                $connection->executeQuery($connection->getDatabasePlatform()->getDummySelectSQL())->free();
            } catch (\Throwable $e) {
                $this->logger?->info(sprintf('Closing the dead Doctrine connection "%s".', $name), ['exception' => $e]);
                $connection->close();
            }
        }
    }

    private function rollBack(Connection $connection, string $name): void
    {
        $this->logger?->warning(sprintf('Rolling back the transaction that a request left open on the Doctrine connection "%s".', $name));

        try {
            for ($level = $connection->getTransactionNestingLevel(); $level > 0; --$level) {
                $connection->rollBack();
            }
        } catch (\Throwable $e) {
            $this->logger?->error(sprintf('The rollback failed. Closing the Doctrine connection "%s".', $name), ['exception' => $e]);
            $connection->close();
        }
    }

    /**
     * @return iterable<string, Connection>
     */
    private function connections(): iterable
    {
        foreach ($this->registry->getConnections() as $name => $connection) {
            if ($connection instanceof Connection) {
                yield (string) $name => $connection;
            }
        }
    }
}
