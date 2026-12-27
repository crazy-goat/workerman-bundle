<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\TcpConnection;

/**
 * @see \CrazyGoat\WorkermanBundle\Worker\WorkerDrain
 */
final class WorkermanPropertiesTest extends TestCase
{
    #[TestWith(['endLingerTimerId'])]
    #[TestWith(['sslHandshakeCompleted'])]
    public function testThePrivatePropertyThatTheWorkerDrainReadsExists(string $property): void
    {
        self::assertTrue((new \ReflectionClass(TcpConnection::class))->hasProperty($property));
    }
}
