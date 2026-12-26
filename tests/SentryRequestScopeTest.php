<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Http\HttpRequestHandler;
use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Http\Response\ResponseConverter;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\DefaultResponseStrategy;
use CrazyGoat\WorkermanBundle\Integration\SentryRequestScope;
use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
use CrazyGoat\WorkermanBundle\Middleware\SymfonyController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function Sentry\addBreadcrumb;
use function Sentry\captureMessage;

use Sentry\Event;

use function Sentry\init;

use Workerman\Protocols\Http\Response;

final class SentryRequestScopeTest extends TestCase
{
    /** @var list<list<string>> */
    private array $breadcrumbsOfEvents = [];

    protected function setUp(): void
    {
        init([
            'default_integrations' => false,
            'before_send' => function (Event $event): null {
                $this->breadcrumbsOfEvents[] = array_values(array_map(
                    static fn(\Sentry\Breadcrumb $breadcrumb): string => (string) $breadcrumb->getMessage(),
                    $event->getBreadcrumbs(),
                ));

                return null;
            },
        ]);
    }

    public function testWithoutAScopeTheDataOfARequestStaysInTheNextOne(): void
    {
        $this->serveTwoRequests(null, false);

        $this->assertSame([['request 1'], ['request 1', 'request 2']], $this->breadcrumbsOfEvents);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function outcomes(): iterable
    {
        yield 'success' => [false];
        yield 'the request throws' => [true];
    }

    #[DataProvider('outcomes')]
    public function testEachRequestHasItsOwnScope(bool $throw): void
    {
        $this->serveTwoRequests(new SentryRequestScope(), $throw);
        captureMessage('after the requests');

        $this->assertSame([['request 1'], ['request 2'], []], $this->breadcrumbsOfEvents);
    }

    private function serveTwoRequests(?SentryRequestScope $scope, bool $throw): void
    {
        $number = 0;
        $middleware = new class ($number, $throw) implements MiddlewareInterface {
            public function __construct(private int $number, private readonly bool $throw)
            {
            }

            public function __invoke(Request $request, callable $next): Response
            {
                addBreadcrumb('test', 'request ' . ++$this->number);
                captureMessage('event');

                return $this->throw ? throw new \RuntimeException('boom') : new Response();
            }
        };
        $controller = new SymfonyController(new HttpHandlerTestKernel(), new ResponseConverter([new DefaultResponseStrategy()]));
        $handler = new HttpRequestHandler($controller, new TestRebootStrategy(), sentry: $scope);
        $handler->withMiddlewares($middleware);

        $errorLog = (string) ini_set('error_log', '/dev/null');
        try {
            $handler(new MockTcpConnection(), new Request("GET / HTTP/1.1\r\nHost: test\r\n\r\n"));
            $handler(new MockTcpConnection(), new Request("GET / HTTP/1.1\r\nHost: test\r\n\r\n"));
        } finally {
            ini_set('error_log', $errorLog);
        }
    }
}
