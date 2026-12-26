<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Handover\Handover;
use CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware;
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
use Workerman\Connection\TcpConnection;

final class PipelineKernel extends Kernel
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

    public function text(Request $request): Response
    {
        $size = $request->query->getInt('size');

        return new Response(\str_repeat($request->query->getString('id'), $size));
    }

    public function file(Request $request): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $size = $request->query->getInt('size');
        $path = $this->runtimeDir . '/file-' . $size;
        if (!\is_file($path)) {
            \file_put_contents($path, \str_repeat('f', $size));
        }

        return new BinaryFileResponse($path, \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['Content-Type' => 'text/plain']);
    }

    public function stream(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $size = $request->query->getInt('size');

        return new StreamedResponse(static function () use ($size): void {
            echo \str_repeat('s', $size);
        });
    }

    public function download(Request $request): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        return new BinaryFileResponse($this->runtimeDir . '/public/big.bin', \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['Content-Type' => 'text/plain']);
    }

    public function sendfile(): Response
    {
        return new Response('', \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['X-Sendfile' => $this->runtimeDir . '/public/big.bin']);
    }

    public function drain(): Response
    {
        (new \ReflectionProperty(Handover::class, 'draining'))->setValue(null, true);

        return new Response('draining');
    }

    public function handles(): Response
    {
        $open = 0;
        foreach (\get_resources('stream') as $stream) {
            $open += \str_ends_with(\stream_get_meta_data($stream)['uri'] ?? '', '/public/big.bin') ? 1 : 0;
        }

        return new Response((string) $open);
    }

    public function connections(): Response
    {
        return new Response((string) \count(TcpConnection::$connections));
    }

    public function memory(): Response
    {
        return new Response((string) \memory_get_usage());
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true]);

        $server = ['name' => 'pipeline', 'listen' => '%env(WMB_PIPELINE_LISTEN)%', 'processes' => 1];
        if (\str_starts_with((string) \getenv('WMB_PIPELINE_LISTEN'), 'https://')) {
            $server['local_cert'] = $this->runtimeDir . '/server.pem';
            $server['local_pk'] = $this->runtimeDir . '/server.key';
        }

        $timeout = \getenv('WMB_PIPELINE_TIMEOUT') === false ? 30 : (int) \getenv('WMB_PIPELINE_TIMEOUT');

        $container->services()->set('test.static_files', StaticFilesMiddleware::class)->args([$this->runtimeDir . '/public'])->public();
        $server['middlewares'] = ['test.static_files'];

        $container->extension('workerman', [
            'x_sendfile' => ['enabled' => true, 'roots' => [$this->runtimeDir . '/public']],
            'connection_timeout' => $timeout,
            'graceful_stop_timeout' => (int) (\getenv('WMB_PIPELINE_STOP_TIMEOUT') ?: 30),
            'keepalive_timeout' => \getenv('WMB_PIPELINE_KEEPALIVE') === false ? $timeout : (int) \getenv('WMB_PIPELINE_KEEPALIVE'),
            'max_package_size' => (int) (\getenv('WMB_PIPELINE_MAX_PACKAGE') ?: 10_485_760),
            'pid_file' => $this->runtimeDir . '/workerman.pid',
            'log_file' => $this->runtimeDir . '/workerman.log',
            'stdout_file' => $this->runtimeDir . '/stdout.log',
            'servers' => [$server],
        ]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        foreach (['text', 'file', 'stream', 'memory', 'download', 'sendfile', 'drain', 'handles', 'connections'] as $name) {
            $routes->add($name, '/' . $name)->controller('kernel::' . $name);
        }
    }
}
