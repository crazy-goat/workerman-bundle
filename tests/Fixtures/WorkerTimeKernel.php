<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Event\WorkerStartedEvent;
use CrazyGoat\WorkermanBundle\Utils;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class WorkerTimeKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $dir)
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

    public function pid(Request $request): Response
    {
        usleep($request->query->getInt('ms') * 1000);

        $size = $request->query->getInt('size');

        return new Response($size > 0 ? str_repeat('x', $size) : (string) getmypid());
    }

    public function sleeping(): Response
    {
        sleep(30);

        return new Response('late');
    }

    public function catching(): Response
    {
        while (!is_file($this->dir . '/release')) {
            try {
                usleep(1000);
            } catch (\Throwable) {
            }
        }

        return new Response('released');
    }

    public function looping(): Response
    {
        $rounds = 0;
        while (!is_file($this->dir . '/release')) {
            ++$rounds;
        }

        return new Response((string) $rounds);
    }

    public function fiber(): Response
    {
        (new \Fiber(function (): void {
            while (!is_file($this->dir . '/release')) {
                usleep(1000);
            }
        }))->start();

        return new Response('late');
    }

    public function locked(): Response
    {
        $file = fopen($this->dir . '/lock', 'c');
        \assert($file !== false);
        flock($file, LOCK_EX);
        usleep(1000);

        return new Response('late');
    }

    public function stuck(): Response
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        \assert($server !== false);
        $client = stream_socket_client('tcp://' . stream_socket_get_name($server, false));
        \assert($client !== false);
        stream_set_timeout($client, 60);

        return new Response((string) fread($client, 1));
    }

    public function descriptors(): Response
    {
        $own = '';
        foreach (glob('/proc/self/fd/*') ?: [] as $descriptor) {
            $own .= @readlink($descriptor) . "\n";
        }
        $process = proc_open(['sh', '-c', 'ls -l /proc/$$/fd'], [1 => ['pipe', 'w']], $pipes);
        \assert($process !== false);
        $child = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        return new Response(substr_count($own, 'workerman.shared-') . ' ' . substr_count($child, 'workerman.shared-'));
    }

    public function hanging(): Response
    {
        register_shutdown_function(static fn(): int => sleep(60));
        sleep(30);

        return new Response('late');
    }

    public function stream(): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        return new StreamedResponse(static function (): void {
            echo 'first';
            ob_flush();
            sleep(30);
        });
    }

    public function blocked(): Response
    {
        pcntl_sigprocmask(SIG_BLOCK, [SIGALRM]);
        usleep(1_200_000);

        return new Response(str_repeat('x', 500_000));
    }

    public function reload(): Response
    {
        Utils::reload();
        usleep(300_000);

        return new Response('reloading');
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $options = json_decode((string) file_get_contents($this->dir . '/config.json'), true, flags: JSON_THROW_ON_ERROR);
        \assert(\is_array($options));

        $container->extension('framework', ['test' => true]);
        $container->extension('workerman', [
            ...(isset($options['metrics']) ? ['metrics' => $options['metrics']] : []),
            ...(isset($options['user']) ? ['user' => $options['user']] : []),
            'pid_file' => $this->dir . '/workerman.pid',
            'log_file' => $this->dir . '/workerman.log',
            'stdout_file' => $this->dir . '/stdout.log',
            'event_loop' => 'select',
            'restart' => $options['restart'] ?? [],
            'connection_timeout' => $options['connection_timeout'] ?? 120,
            'keepalive_timeout' => $options['keepalive_timeout'] ?? 30,
            'servers' => [[
                'name' => 'time',
                'listen' => 'http+unix://' . $this->dir . '/app.sock',
                'processes' => $options['processes'] ?? 1,
                'max_execution_time' => $options['max_execution_time'] ?? 0,
                'hard_execution_time' => $options['hard_execution_time'] ?? 0,
                'request_id' => $options['request_id'] ?? false,
            ]],
            'reload_strategy' => $options['reload_strategy'] ?? [],
        ]);
        $container->services()
            ->set(WorkerTimeRecorder::class)
            ->args([$this->dir])
            ->tag('kernel.event_listener', ['event' => WorkerStartedEvent::class, 'method' => 'onStarted'])
            ->tag('kernel.event_listener', ['event' => TerminateEvent::class, 'method' => 'onTerminate']);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        foreach (['pid', 'sleeping', 'catching', 'looping', 'fiber', 'locked', 'hanging', 'stream', 'reload', 'blocked', 'stuck', 'descriptors'] as $name) {
            $routes->add($name, '/' . $name)->controller('kernel::' . $name);
        }
        $routes->add('terminate', '/terminate')->controller('kernel::pid');
    }
}
