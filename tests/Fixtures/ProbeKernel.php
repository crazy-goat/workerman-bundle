<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Http\RequestId;
use CrazyGoat\WorkermanBundle\Integration\RequestIdLogProcessor;
use CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware;
use CrazyGoat\WorkermanBundle\Test\App\TestMiddleware;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class ProbeKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $runtimeDir)
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new WorkermanBundle()];
    }

    public function getCacheDir(): string
    {
        return $this->runtimeDir . '/cache/' . $this->environment;
    }

    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    public function getLogDir(): string
    {
        return $this->runtimeDir . '/log';
    }

    public function app(Request $request): Response
    {
        return new Response('app ' . getmypid() . ' ' . $request->getClientIp());
    }

    public function stream(): StreamedResponse
    {
        return new StreamedResponse(static function (): void {
            echo 'streamed ';
            flush();
            echo 'body';
        });
    }

    public function file(): BinaryFileResponse
    {
        return new BinaryFileResponse($this->runtimeDir . '/public/big.bin', headers: ['Content-Type' => 'application/octet-stream']);
    }

    public function requestId(Request $request): Response
    {
        $record = (new RequestIdLogProcessor())(['extra' => []]);
        assert(\is_array($record));

        return new Response(json_encode([
            'attribute' => $request->attributes->get(RequestId::ATTRIBUTE),
            'header' => $request->headers->get('X-Request-Id'),
            'server' => $request->server->get('HTTP_X_REQUEST_ID'),
            'log' => $record['extra']['request_id'] ?? null,
        ], JSON_THROW_ON_ERROR), headers: ['x-request-id' => 'from-the-app']);
    }

    public function fail(): never
    {
        throw new \RuntimeException('failed');
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->parameters()->set('env(WMB_PROBE_TRUSTED)', '');
        $container->parameters()->set('env(WMB_PROBE_ACCESS_LOG)', '');
        $container->parameters()->set('env(WMB_PROBE_REQUEST_ID)', '0');

        $container->extension('framework', [
            'test' => true,
            'trusted_proxies' => '%env(WMB_PROBE_TRUSTED)%',
            'trusted_headers' => ['x-forwarded-for'],
        ]);

        $container->services()->set(TestMiddleware::class)->args(['X-Middleware', '1']);
        $container->services()->set(StaticFilesMiddleware::class)->args([$this->runtimeDir . '/public']);

        $container->extension('workerman', [
            'pid_file' => $this->runtimeDir . '/workerman.pid',
            'log_file' => $this->runtimeDir . '/workerman.log',
            'stdout_file' => $this->runtimeDir . '/stdout.log',
            'reload_strategy' => ['max_requests' => ['active' => true, 'requests' => '%env(int:WMB_PROBE_MAX_REQUESTS)%', 'dispersion' => 0]],
            'servers' => [[
                'name' => 'probed',
                'listen' => '%env(WMB_PROBE_LISTEN)%',
                'processes' => 1,
                'health_check' => '/_health',
                'request_id' => '%env(bool:WMB_PROBE_REQUEST_ID)%',
                'access_log' => [
                    'path' => '%env(WMB_PROBE_ACCESS_LOG)%',
                    'health_checks' => '%env(bool:WMB_PROBE_LOG_HEALTH)%',
                ],
                'middlewares' => [TestMiddleware::class, StaticFilesMiddleware::class],
                'proxy_protocol' => [
                    'enabled' => '%env(bool:WMB_PROBE_PROXY)%',
                    'trusted_sources' => ['127.0.0.1'],
                ],
            ]],
        ]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('health', '/_health')->controller('kernel::app');
        $routes->add('app', '/app')->controller('kernel::app');
        $routes->add('stream', '/stream')->controller('kernel::stream');
        $routes->add('file', '/file')->controller('kernel::file');
        $routes->add('fail', '/fail')->controller('kernel::fail');
        $routes->add('request_id', '/request-id')->controller('kernel::requestId');
    }
}
