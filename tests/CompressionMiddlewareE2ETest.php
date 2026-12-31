<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
#[Group('e2e')]
final class CompressionMiddlewareE2ETest extends TestCase
{
    use RequiresLiveServer;

    private const PATH = '/response_test_json';

    public function testServerWithTheMiddlewareSendsGzip(): void
    {
        $response = $this->get(TestPorts::third());

        self::assertSame('gzip', $response->getHeaderLine('Content-Encoding'));
        self::assertSame('Accept-Encoding', $response->getHeaderLine('Vary'));
        $body = (string) $response->getBody();
        self::assertSame((string) strlen($body), $response->getHeaderLine('Content-Length'));
        self::assertSame('{"hello":"world"}', gzdecode($body));
    }

    public function testServerWithoutTheMiddlewareSendsPlainText(): void
    {
        $response = $this->get(TestPorts::second());

        self::assertSame('', $response->getHeaderLine('Content-Encoding'));
        self::assertSame('{"hello":"world"}', (string) $response->getBody());
    }

    private function get(int $port): \Psr\Http\Message\ResponseInterface
    {
        $socket = @fsockopen(TestPorts::connectHost(), $port, $errorCode, $errorMessage, 1);
        if ($socket === false) {
            self::failLiveServer(sprintf('Live Workerman server is not running on port %d (%s)', $port, $errorMessage));
        }
        fclose($socket);

        return BoundedHttpClient::create(['decode_content' => false])->request('GET', TestPorts::url($port, self::PATH), [
            'headers' => ['Accept-Encoding' => 'gzip'],
        ]);
    }
}
