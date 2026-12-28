<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http;

use CrazyGoat\WorkermanBundle\Exception\ClientInputExceptionInterface;
use CrazyGoat\WorkermanBundle\Handover\Handover;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\FileCleanupState;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\HeadResponse;
use CrazyGoat\WorkermanBundle\Integration\SentryRequestScope;
use CrazyGoat\WorkermanBundle\Middleware\DoctrineConnectionMiddleware;
use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
use CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware;
use CrazyGoat\WorkermanBundle\Middleware\SymfonyController;
use CrazyGoat\WorkermanBundle\Reboot\Strategy\RebootStrategyInterface;
use CrazyGoat\WorkermanBundle\Reboot\Strategy\StackRebootStrategy;
use CrazyGoat\WorkermanBundle\Utils;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http;
use Workerman\Protocols\Http\Response as WorkermanResponse;

final class HttpRequestHandler implements StaticFileHandlerInterface, MiddlewareDispatchInterface
{
    /** @var MiddlewareInterface[] */
    private array $middlewares = [];
    /** @var array<string, mixed> */
    private array $staticFileConfig = [];
    private ?StaticFilesMiddleware $staticFilesMiddleware = null;

    private ?\Closure $pipeline = null;

    private ?AccessLog $accessLog = null;

    public function __construct(
        private readonly SymfonyController         $controller,
        private RebootStrategyInterface            $rebootStrategy,
        private readonly ?LoggerInterface          $logger = null,
        private readonly ?DoctrineConnectionMiddleware $doctrine = null,
        private readonly ?SentryRequestScope       $sentry = null,
    ) {
    }

    public function withMiddlewares(MiddlewareInterface ...$middlewares): self
    {
        $this->middlewares = $middlewares;
        $this->pipeline = null;

        return $this;
    }

    public function withRootDirectory(?string $rootDirectory): self
    {
        if ($rootDirectory === null) {
            return $this;
        }
        $allowedExtensions = $this->staticFileConfig['allowed_extensions'] ?? [];
        $this->staticFilesMiddleware = new StaticFilesMiddleware(rtrim($rootDirectory, '/'), $allowedExtensions);
        $this->pipeline = null;

        return $this;
    }

    /**
     * @internal
     */
    public function withAccessLog(AccessLog $accessLog): void
    {
        $this->accessLog = $accessLog;
    }

    /**
     * @internal
     */
    public function overrideRebootStrategy(string $id, RebootStrategyInterface $strategy): void
    {
        $stack = $this->rebootStrategy instanceof StackRebootStrategy
            ? $this->rebootStrategy
            : new StackRebootStrategy([$this->rebootStrategy]);
        $this->rebootStrategy = $stack->with($id, $strategy);
    }

    public function withStaticFileConfig(array $staticFileConfig): self
    {
        $this->staticFileConfig = $staticFileConfig;
        return $this;
    }

    private function getPipeline(): \Closure
    {
        if ($this->pipeline instanceof \Closure) {
            return $this->pipeline;
        }

        $middlewares = $this->middlewares;
        if ($this->staticFilesMiddleware instanceof StaticFilesMiddleware) {
            $middlewares[] = $this->staticFilesMiddleware;
        }
        if ($this->doctrine instanceof DoctrineConnectionMiddleware) {
            array_unshift($middlewares, $this->doctrine);
        }

        $this->pipeline = fn(Request $request, callable $controller): Http\Response
            => (new MiddlewareDispatcher($middlewares, $controller))($request);

        return $this->pipeline;
    }

    private function sendResponse(TcpConnection $connection, Http\Response $response, Request $request): bool
    {
        $asksToClose = ConnectionIntent::responseAsksToClose($response->getHeaders());
        $responseAlreadySent = $connection->context instanceof \stdClass
            && isset($connection->context->responseSentDirectly);
        if ($responseAlreadySent) {
            unset($connection->context->responseSentDirectly);

            return $asksToClose;
        }

        $response = $this->withoutBodyForHead($this->withoutContentForStatus(clone $response), $request);
        $response->withProtocolVersion($request->protocolVersion());
        DateHeader::addTo($response);
        RequestId::addTo($response);
        if ($this->shouldCloseConnection($request)) {
            $response->header('Connection', 'close');
        }

        $connection->send(Http::encode($response, $connection), true);
        FileStream::track($connection);
        $this->accessLog?->record($response);

        if ($connection->context instanceof \stdClass
            && ($connection->context->pendingCleanup ?? null) instanceof FileCleanupState
        ) {
            $connection->context->pendingCleanup->release($connection, $this->logger ?? new NullLogger());
        }

        return $asksToClose;
    }

    private function withoutContentForStatus(WorkermanResponse $response): WorkermanResponse
    {
        $status = $response->getStatusCode();
        if ($status !== 204 && $status !== 304) {
            return $response;
        }

        $headers = $response->getHeaders();
        if ($status === 204) {
            $headers = array_filter(
                $headers,
                static fn(int|string $name): bool => strcasecmp((string) $name, 'Content-Length') !== 0,
                \ARRAY_FILTER_USE_KEY,
            );
        }
        $length = $status === 304 && $response instanceof HeadResponse ? $response->contentLength : 0;

        return (new HeadResponse($status, $headers, $length))->withStatus($status, $response->getReasonPhrase());
    }

    private function withoutBodyForHead(WorkermanResponse $response, Request $request): WorkermanResponse
    {
        if ($request->method() !== 'HEAD' || ($response->file === null && $response->rawBody() === '')) {
            return $response;
        }

        $file = $response->file;
        $length = match (true) {
            $file === null => \strlen($response->rawBody()),
            $file['length'] > 0 => $file['length'],
            default => max(0, (int) @filesize($file['file']) - $file['offset']),
        };

        return (new HeadResponse($response->getStatusCode(), $response->getHeaders(), $length))
            ->withStatus($response->getStatusCode(), $response->getReasonPhrase());
    }

    private function doTerminate(string $errorPrefix = 'Kernel termination failed'): void
    {
        try {
            $this->controller->terminateIfNeeded();
        } catch (\Throwable $e) {
            if ($this->logger instanceof LoggerInterface) {
                $this->logger->error($errorPrefix, [
                    'exception' => $e,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            } else {
                error_log(sprintf(
                    '%s: %s in %s:%d',
                    $errorPrefix,
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine(),
                ));
            }
        }
    }

    private function shouldCloseConnection(Request $request): bool
    {
        return ConnectionIntent::shouldClose($request);
    }

    private function isClientError(\Throwable $e): bool
    {
        return $e instanceof ClientInputExceptionInterface;
    }

    private function buildErrorResponse(bool $clientError): WorkermanResponse
    {
        if ($clientError) {
            return new WorkermanResponse(400, [], 'Bad Request');
        }

        return new WorkermanResponse(500, [], 'Internal Server Error');
    }

    private function logThrowable(\Throwable $e, bool $clientError): void
    {
        if ($this->logger instanceof LoggerInterface) {
            if ($clientError) {
                $this->logger->debug('Client request rejected: ' . $e->getMessage(), [
                    'exception' => $e,
                ]);
            } else {
                $this->logger->error('Request lifecycle failed', [
                    'exception' => $e,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            }
        } elseif (!$clientError) {
            error_log(sprintf(
                'Request lifecycle failed: %s in %s:%d',
                $e->getMessage(),
                $e->getFile(),
                $e->getLine(),
            ));
        }
    }

    public function __invoke(TcpConnection $connection, Request $request): void
    {
        $this->sentry?->begin();

        try {
            $asksToClose = $this->handle($connection, $request);
        } finally {
            $this->sentry?->end();
        }

        if ($asksToClose || $this->shouldCloseConnection($request)) {
            FileStream::closeAfter($connection);
        }

        if (!Handover::isDraining() && $this->rebootStrategy->shouldReboot()) {
            Utils::reload();
        }
    }

    private function abandon(TcpConnection $connection, Request $request): void
    {
        if ($request->protocolVersion() === '1.0') {
            $connection->close();

            return;
        }

        FileStream::closeAfter($connection);
    }

    private function handle(TcpConnection $connection, Request $request): bool
    {
        $asksToClose = false;
        $this->accessLog?->begin($connection);
        $connection->headers = [];
        $controllerCall = fn(Request $input): Http\Response => ($this->controller)($input, $connection);
        $pipeline = $this->getPipeline();

        try {
            $response = $pipeline($request, $controllerCall);
            $asksToClose = $this->sendResponse($connection, $response, $request);
        } catch (\Throwable $e) {
            $clientError = $this->isClientError($e);
            $this->logThrowable($e, $clientError);
            try {
                if ($connection->context instanceof \stdClass && isset($connection->context->responseSentDirectly)) {
                    unset($connection->context->responseSentDirectly);
                    $this->abandon($connection, $request);
                } else {
                    $this->sendResponse($connection, $this->buildErrorResponse($clientError), $request);
                }
            } catch (\Throwable $sendError) {
                $this->logThrowable($sendError, false);
                $this->abandon($connection, $request);
            }
        }

        $this->accessLog?->write($connection, $request);
        $this->doTerminate();

        return $asksToClose;
    }
}
