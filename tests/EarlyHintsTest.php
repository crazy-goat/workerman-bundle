<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Http\EarlyHints;
use CrazyGoat\WorkermanBundle\Http\HttpRequestHandler;
use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Http\Response\ResponseConverter;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\DefaultResponseStrategy;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\StreamedResponseStrategy;
use CrazyGoat\WorkermanBundle\Middleware\SymfonyController;
use CrazyGoat\WorkermanBundle\Reboot\Strategy\RebootStrategyInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\WebLink\HttpHeaderSerializer;
use Symfony\Component\WebLink\Link;
use Workerman\Connection\TcpConnection;

final class EarlyHintsTest extends TestCase
{
    private const HINT = "HTTP/1.1 103 Early Hints\r\nLink: </style.css>; rel=\"preload\"\r\n\r\n";

    private EarlyHintsCaptureConnection $connection;

    protected function setUp(): void
    {
        EarlyHints::configure(true);
        $this->connection = new EarlyHintsCaptureConnection();
        $this->connection->context = new \stdClass();
    }

    protected function tearDown(): void
    {
        EarlyHints::configure(false);
    }

    public function testHintIsSentBeforeTheFinalResponse(): void
    {
        $this->handle(fn(): SymfonyResponse => $this->hint('/style.css')->setContent('final body'));

        self::assertCount(2, $this->connection->sentData);
        self::assertSame(self::HINT, $this->connection->sentData[0]);
        self::assertStringStartsWith('HTTP/1.1 200 OK', $this->connection->sentData[1]);
        self::assertStringEndsWith('final body', $this->connection->sentData[1]);
        self::assertFalse($this->connection->closed);
    }

    public function testSecondRequestOnKeepAliveConnectionHasNoOldLinks(): void
    {
        $this->handle(fn(): SymfonyResponse => $this->hint('/first.css'));
        $this->handle(fn(): SymfonyResponse => $this->hint('/style.css'));

        self::assertCount(4, $this->connection->sentData);
        self::assertSame(self::HINT, $this->connection->sentData[2]);
        self::assertStringStartsWith('HTTP/1.1 200 OK', $this->connection->sentData[3]);
        self::assertFalse($this->connection->closed);
    }

    public function testTwoHintsInOneRequest(): void
    {
        $this->handle(function (): SymfonyResponse {
            $response = $this->hint('/style.css');

            return $this->hint('/app.js', $response);
        });

        self::assertCount(3, $this->connection->sentData);
        self::assertSame(self::HINT, $this->connection->sentData[0]);
        self::assertSame(
            "HTTP/1.1 103 Early Hints\r\nLink: </style.css>; rel=\"preload\"\r\nLink: </app.js>; rel=\"preload\"\r\n\r\n",
            $this->connection->sentData[1],
        );
    }

    public function testHttp10RequestGetsNoHint(): void
    {
        $this->handle(fn(): SymfonyResponse => $this->hint('/style.css'), '1.0');

        self::assertCount(1, $this->connection->sentData);
        self::assertStringStartsWith('HTTP/1.0 200 OK', $this->connection->sentData[0]);
    }

    public function testDisabledOptionGivesNoHint(): void
    {
        EarlyHints::configure(false);

        $this->handle(fn(): SymfonyResponse => $this->hint('/style.css'));

        self::assertCount(1, $this->connection->sentData);
        self::assertStringStartsWith('HTTP/1.1 200 OK', $this->connection->sentData[0]);
    }

    public function testComposerAutoloadDoesNotLoadThePolyfill(): void
    {
        $composer = (string) file_get_contents(\dirname(__DIR__) . '/composer.json');

        self::assertStringNotContainsString('polyfill_headers_send', $composer);
    }

    public function testCookiesAndOtherHeadersAreNotInTheHint(): void
    {
        $this->handle(function (): SymfonyResponse {
            $response = new SymfonyResponse('', \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['X-Secret' => 'secret']);
            $response->headers->setCookie(Cookie::create('session', 'secret'));

            return $this->hint('/style.css', $response);
        });

        self::assertSame(self::HINT, $this->connection->sentData[0]);
    }

    #[DataProvider('unsafeValueProvider')]
    public function testLinkWithControlCharacterIsRejected(string $unsafe): void
    {
        $this->handle(static function () use ($unsafe): SymfonyResponse {
            $response = new SymfonyResponse();
            $response->headers->set('Link', [$unsafe, '</style.css>; rel="preload"']);

            set_error_handler(static fn(): bool => true);
            try {
                $response->sendHeaders(103);
            } finally {
                restore_error_handler();
            }

            return new SymfonyResponse();
        });

        self::assertSame(self::HINT, $this->connection->sentData[0]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeValueProvider(): iterable
    {
        yield 'CRLF' => ["</a>\r\nSet-Cookie: a=b"];
        yield 'LF' => ["</a>\nSet-Cookie: a=b"];
        yield 'CR' => ["</a>\rSet-Cookie: a=b"];
        yield 'NUL' => ["</a>\0"];
        yield 'DEL' => ["</a>\x7F"];
    }

    public function testOtherStatusAndDirectCallSendNothing(): void
    {
        $this->handle(function (): SymfonyResponse {
            (new SymfonyResponse('', \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['Link' => '</a>']))->sendHeaders(102);
            headers_send(103);

            return new SymfonyResponse();
        });

        self::assertCount(1, $this->connection->sentData);
    }

    public function testHintFromStreamCallbackSendsNothing(): void
    {
        $this->handle(fn(): SymfonyResponse => new StreamedResponse(function (): void {
            $this->hint('/style.css');
            echo 'chunk';
        }));

        self::assertStringNotContainsString('103 Early Hints', implode('', $this->connection->sentData));
        self::assertStringContainsString('chunk', implode('', $this->connection->sentData));
    }

    public function testHintAfterAnExceptionSendsNothing(): void
    {
        $this->handle(static fn(): SymfonyResponse => throw new \RuntimeException('boom'));
        $this->hint('/style.css');

        self::assertCount(1, $this->connection->sentData);
        self::assertStringStartsWith('HTTP/1.1 500', $this->connection->sentData[0]);
    }

    public function testHintFromAnotherFiberSendsNothing(): void
    {
        $this->handle(function (): SymfonyResponse {
            (new \Fiber(fn(): SymfonyResponse => $this->hint('/style.css')))->start();

            return new SymfonyResponse();
        });

        self::assertCount(1, $this->connection->sentData);
    }

    private function hint(string $href, ?SymfonyResponse $response = null): SymfonyResponse
    {
        $controller = new class extends AbstractController {
            public function hint(string $href, ?SymfonyResponse $response): SymfonyResponse
            {
                return $this->sendEarlyHints([new Link('preload', $href)], $response);
            }
        };
        $container = new Container();
        $container->set('web_link.http_header_serializer', new HttpHeaderSerializer());
        $controller->setContainer($container);

        return $controller->hint($href, $response);
    }

    /**
     * @param \Closure(): SymfonyResponse $action
     */
    private function handle(\Closure $action, string $protocolVersion = '1.1'): void
    {
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('handle')->willReturnCallback($action);
        $controller = new SymfonyController(
            $kernel,
            new ResponseConverter([new StreamedResponseStrategy(), new DefaultResponseStrategy()]),
        );
        $reboot = $this->createStub(RebootStrategyInterface::class);
        $handler = new HttpRequestHandler($controller, $reboot, new NullLogger());

        $handler($this->connection, new Request("GET / HTTP/{$protocolVersion}\r\nHost: test\r\n\r\n"));
    }
}

final class EarlyHintsCaptureConnection extends TcpConnection
{
    /** @var list<string> */
    public array $sentData = [];
    public bool $closed = false;
    public float $lingerTimeout = 0.0;

    public function __construct()
    {
    }

    public function send(mixed $sendBuffer, bool $raw = false): bool
    {
        $this->sentData[] = (string) $sendBuffer;

        return true;
    }

    public function close(mixed $data = null, bool $raw = false): void
    {
        $this->closed = true;
    }
}
