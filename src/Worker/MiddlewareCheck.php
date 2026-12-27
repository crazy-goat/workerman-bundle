<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Exception\InvalidMiddlewareException;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
use Workerman\Events\Select;
use Workerman\Timer;
use Workerman\Worker;

/**
 * @internal
 */
final class MiddlewareCheck
{
    private const PASSED = 'passed';

    /**
     * @param mixed[] $config
     * @throws InvalidMiddlewareException
     */
    public static function assertCreatable(KernelFactory $kernelFactory, #[\SensitiveParameter] array $config, int $timeout): void
    {
        $middlewares = self::middlewares($config);
        if ($middlewares === []) {
            return;
        }

        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        $pid = $pair === false ? -1 : pcntl_fork();
        if ($pair === false || $pid === -1) {
            throw new InvalidMiddlewareException('Cannot check the middlewares: the process cannot fork.');
        }
        [$report, $channel] = $pair;

        if ($pid === 0) {
            fclose($report);
            self::createInChild($kernelFactory, $config, $middlewares, $channel);
        }

        fclose($channel);
        $result = StartReport::read($report, $timeout);
        fclose($report);
        if ($result === null) {
            posix_kill($pid, \SIGKILL);
        }
        pcntl_waitpid($pid, $status);

        if ($result !== self::PASSED) {
            throw new InvalidMiddlewareException(match ($result) {
                null => sprintf('The check of the middlewares did not end within %d seconds.', $timeout),
                '' => 'The process that checks the middlewares ended without an answer. See the output above.',
                default => $result,
            });
        }
    }

    /**
     * @param mixed[] $config
     * @return array<string, string>
     */
    private static function middlewares(#[\SensitiveParameter] array $config): array
    {
        $middlewares = [];
        foreach (\is_array($config['servers'] ?? null) ? $config['servers'] : [] as $server) {
            if (!\is_array($server)) {
                continue;
            }

            foreach (\is_array($server['middlewares'] ?? null) ? $server['middlewares'] : [] as $id) {
                if (\is_string($id)) {
                    $middlewares[$id] ??= \is_string($server['name'] ?? null) ? $server['name'] : '';
                }
            }
        }

        return $middlewares;
    }

    /**
     * @param mixed[] $config
     * @param array<string, string> $middlewares
     * @param resource $channel
     */
    private static function createInChild(KernelFactory $kernelFactory, #[\SensitiveParameter] array $config, array $middlewares, mixed $channel): never
    {
        $subject = 'The check of the middlewares failed';
        try {
            $user = \is_string($config['user'] ?? null) ? $config['user'] : '';
            $group = \is_string($config['group'] ?? null) ? $config['group'] : '';
            if (!WorkerAccount::isApplied($user, $group) && ($user !== '' || $group !== '') && !WorkerAccount::switchTo($user, $group)) {
                throw new \RuntimeException('cannot switch to the user of the workers');
            }

            $loop = Worker::$eventLoopClass ?: Select::class;
            $event = new $loop();
            Worker::$globalEvent = $event;
            Timer::init($event);

            $container = $kernelFactory->bootKernel('web=1&worker=1')->getContainer();
            foreach ($middlewares as $id => $server) {
                $subject = sprintf('The middleware "%s" of the server "%s" cannot be created', $id, $server);
                if (!$container->get($id) instanceof MiddlewareInterface) {
                    throw new InvalidMiddlewareException(sprintf('Service "%s" must implement "%s"', $id, MiddlewareInterface::class));
                }
            }

            fwrite($channel, self::PASSED . "\n");
        } catch (\Throwable $e) {
            fwrite($channel, sprintf("%s. %s\n", $subject, StartReport::describe($e)));
        }

        posix_kill(posix_getpid(), \SIGKILL);
        exit(1);
    }
}
