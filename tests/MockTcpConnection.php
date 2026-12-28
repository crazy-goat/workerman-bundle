<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use Workerman\Connection\TcpConnection;

class MockTcpConnection extends TcpConnection
{
    /** @var list<string> */
    public array $sentData = [];
    public bool $closed = false;

    public function __construct()
    {
    }

    public function send(mixed $sendBuffer, bool $raw = false): bool
    {
        $this->sentData[] = is_string($sendBuffer) ? $sendBuffer : (string) $sendBuffer;
        return true;
    }

    public function close(mixed $data = null, bool $raw = false): void
    {
        $this->closed = true;
    }

    public function end(mixed $data = null, bool $raw = false): void
    {
        $this->closed = true;
    }
}
