<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('e2e')]
final class EarlyHintsE2ETest extends TestCase
{
    use RequiresLiveServer;

    public function testHintReachesTheSocketBeforeTheFinalResponseOnEveryRequest(): void
    {
        $socket = $this->connect(TestPorts::second());

        foreach ([1, 2] as $attempt) {
            $raw = $this->request($socket);

            self::assertStringStartsWith(
                "HTTP/1.1 103 Early Hints\r\nLink: </style.css>; rel=\"preload\"\r\n\r\nHTTP/1.1 200 OK\r\n",
                $raw,
                "Request {$attempt}",
            );
        }

        fclose($socket);
    }

    public function testServerWithoutTheOptionSendsNoHint(): void
    {
        $socket = $this->connect(TestPorts::http());

        self::assertStringStartsWith('HTTP/1.1 200 OK', $this->request($socket));

        fclose($socket);
    }

    /**
     * @return resource
     */
    private function connect(int $port)
    {
        $socket = @fsockopen(TestPorts::connectHost(), $port, $errorCode, $errorMessage, 1.0);
        if ($socket === false) {
            self::failLiveServer('Test server is not running: ' . $errorMessage);
        }
        stream_set_timeout($socket, 2);

        return $socket;
    }

    /**
     * @param resource $socket
     */
    private function request($socket): string
    {
        fwrite($socket, "GET /response_test_early_hints HTTP/1.1\r\nHost: localhost\r\n\r\n");

        $raw = '';
        while (!str_ends_with($raw, 'after early hints')) {
            $chunk = fread($socket, 8192);
            if ($chunk === false || $chunk === '') {
                self::fail('Incomplete response: ' . $raw);
            }
            $raw .= $chunk;
        }

        return $raw;
    }
}
