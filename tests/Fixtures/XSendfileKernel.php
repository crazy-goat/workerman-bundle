<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Middleware\CompressionMiddleware;
use CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class XSendfileKernel extends Kernel implements EventSubscriberInterface
{
    use MicroKernelTrait;

    public function __construct(private readonly string $dir, private readonly string $listen)
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new WorkermanBundle()];
    }

    public function getCacheDir(): string
    {
        return $this->dir . '/cache/' . $this->environment;
    }

    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    public function getLogDir(): string
    {
        return $this->dir . '/log';
    }

    public function boot(): void
    {
        BinaryFileResponse::trustXSendfileTypeHeader();
        parent::boot();
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => 'onTerminate'];
    }

    public function send(Request $request): Response
    {
        $response = new Response((string) $request->query->get('body', ''), $request->query->getInt('status', 200), [
            'X-Sendfile' => (string) $request->query->get('path'),
            'Content-Disposition' => 'attachment; filename="report.txt"',
            'Cache-Control' => 'private, max-age=60',
            'ETag' => '"app-etag"',
        ]);
        $response->headers->setCookie(Cookie::create('seen', '1'));

        return $response;
    }

    public function binary(): BinaryFileResponse
    {
        return new BinaryFileResponse($this->dir . '/private/report.txt', \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['Content-Type' => 'text/plain']);
    }

    public function handOff(Request $request): BinaryFileResponse
    {
        $request->headers->set('X-Sendfile-Type', 'X-Sendfile');

        return $this->binary();
    }

    public function temporary(): BinaryFileResponse
    {
        \file_put_contents($this->dir . '/temporary', 'temporary file');
        $response = new BinaryFileResponse($this->dir . '/temporary', \Symfony\Component\HttpFoundation\Response::HTTP_OK, [
            'Content-Type' => 'text/plain',
            'X-Sendfile' => $this->dir . '/private/report.txt',
        ]);

        return $response->deleteFileAfterSend();
    }

    public function onTerminate(TerminateEvent $event): void
    {
        \file_put_contents($this->dir . '/terminated', $event->getRequest()->getPathInfo() . "\n", \FILE_APPEND);
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true]);
        $container->extension('workerman', [
            'pid_file' => $this->dir . '/workerman.pid',
            'log_file' => $this->dir . '/workerman.log',
            'stdout_file' => $this->dir . '/stdout.log',
            'x_sendfile' => ['enabled' => '%env(bool:WMB_XS_ENABLED)%', 'roots' => ['%env(WMB_XS_DIR)%/private']],
            'servers' => [[
                'name' => 'x-sendfile',
                'listen' => $this->listen,
                'processes' => 1,
                'middlewares' => ['test.compression', 'test.static_files'],
            ]],
        ]);

        $services = $container->services();
        $services->set('test.compression', CompressionMiddleware::class)->args([0])->public();
        $services->set('test.static_files', StaticFilesMiddleware::class)->args([$this->dir . '/public'])->public();
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('send', '/send')->controller('kernel::send');
        $routes->add('binary', '/binary')->controller('kernel::binary');
        $routes->add('hand_off', '/hand-off')->controller('kernel::handOff');
        $routes->add('temporary', '/temporary')->controller('kernel::temporary');
    }
}
