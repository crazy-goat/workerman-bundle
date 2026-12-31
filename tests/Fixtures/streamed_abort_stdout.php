<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Http\Response\Strategy\StreamedResponseStrategy;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Workerman\Connection\TcpConnection;

require __DIR__ . '/../../vendor/autoload.php';

$connection = new class extends TcpConnection {
    private int $sends = 0;

    public function __construct()
    {
    }

    public function send(mixed $sendBuffer, bool $raw = false): bool
    {
        return ++$this->sends <= 2;
    }

    public function destroy(): void
    {
    }

    public function __destruct()
    {
    }
};

(new StreamedResponseStrategy())->convert(new StreamedResponse(static function (): void {
    $pipe = popen(escapeshellarg(PHP_BINARY) . ' -r "echo str_repeat(\'x\', 20 * 1048576);"', 'r');
    assert($pipe !== false);
    fpassthru($pipe);
    pclose($pipe);

    fwrite(STDERR, 'done');
}), [], $connection, '1.1');
