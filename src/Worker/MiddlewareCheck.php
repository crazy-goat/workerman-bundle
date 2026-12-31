<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Exception\InvalidMiddlewareException;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
use CrazyGoat\WorkermanBundle\Middleware\RootDirectory;
use Symfony\Component\VarExporter\LazyObjectInterface;
use Workerman\Events\Select;
use Workerman\Timer;
use Workerman\Worker;

/**
 * @internal
 */
final class MiddlewareCheck
{
    private const PASSED = 'passed';

    private const WARMED = "warmed\n";

    private const REPORT_BYTES = 4000;

    private ?string $result = null;

    /**
     * @param mixed[] $config
     * @throws InvalidMiddlewareException
     */
    public function assertCreatable(KernelFactory $kernelFactory, #[\SensitiveParameter] array $config, int $timeout): void
    {
        if (self::middlewares($config) === []) {
            return;
        }

        $result = $this->result ?? $this->checkInOwnChild($kernelFactory, $config, $timeout);
        if ($result !== self::PASSED) {
            throw new InvalidMiddlewareException($result !== '' ? $result : 'The process that checks the middlewares ended without an answer. See the output above.');
        }
    }

    public static function initialize(object $middleware): void
    {
        if ($middleware instanceof LazyObjectInterface) {
            $middleware->initializeLazyObject();

            return;
        }

        if (\PHP_VERSION_ID >= 80400) {
            (new \ReflectionMethod(\ReflectionClass::class, 'initializeLazyObject'))->invoke(new \ReflectionClass($middleware), $middleware);
        }
    }

    /**
     * @param resource $channel
     * @param mixed[] $config
     */
    public static function reportAfterWarmup(mixed $channel, KernelFactory $kernelFactory, #[\SensitiveParameter] array $config): void
    {
        fwrite($channel, self::WARMED);
        fwrite($channel, self::createAll($kernelFactory, $config) . "\n");
    }

    /**
     * @return array{resource|null, resource|null}
     */
    public static function openChannel(): array
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);

        return $pair === false ? [null, null] : [$pair[0], $pair[1]];
    }

    /**
     * @param resource|null $report
     */
    public function collect(mixed $report, bool $completed, int $timeout): bool
    {
        if ($report === null) {
            return false;
        }

        stream_set_blocking($report, false);
        $received = (string) stream_get_contents($report);
        if (!str_starts_with($received, self::WARMED)) {
            return false;
        }

        $this->result = $completed ? explode("\n", $received)[1] ?? '' : $this->timeoutReason($timeout);

        return true;
    }

    private function timeoutReason(int $timeout): string
    {
        return sprintf('The check of the middlewares did not end within %d seconds.', $timeout);
    }

    /**
     * @param mixed[] $config
     */
    private static function createAll(KernelFactory $kernelFactory, #[\SensitiveParameter] array $config): string
    {
        $middlewares = self::middlewares($config);
        if ($middlewares === []) {
            return self::PASSED;
        }

        $subject = 'The check of the middlewares failed';
        RootDirectory::allowMissing(false);
        try {
            $user = \is_string($config['user'] ?? null) ? $config['user'] : '';
            $group = \is_string($config['group'] ?? null) ? $config['group'] : '';
            if (($user !== '' || $group !== '') && !WorkerAccount::isApplied($user, $group) && !WorkerAccount::switchTo($user, $group)) {
                throw new \RuntimeException('cannot switch to the user of the workers');
            }

            $loop = Worker::$eventLoopClass ?: Select::class;
            $event = new $loop();
            Worker::$globalEvent = $event;
            Timer::init($event);

            $container = $kernelFactory->bootKernel('web=1&worker=1')->getContainer();
            foreach ($middlewares as $id => $server) {
                $subject = sprintf('The middleware "%s" of the server "%s" cannot be created', $id, $server);
                $middleware = $container->get($id);
                if (!$middleware instanceof MiddlewareInterface) {
                    throw new InvalidMiddlewareException(sprintf('Service "%s" must implement "%s"', $id, MiddlewareInterface::class));
                }
                self::initialize($middleware);
            }

            return self::PASSED;
        } catch (\Throwable $e) {
            return substr(sprintf('%s. %s', $subject, StartReport::describe($e)), 0, self::REPORT_BYTES);
        }
    }

    /**
     * @param mixed[] $config
     * @throws InvalidMiddlewareException
     */
    private function checkInOwnChild(KernelFactory $kernelFactory, #[\SensitiveParameter] array $config, int $timeout): string
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        $pid = $pair === false ? -1 : pcntl_fork();
        if ($pair === false || $pid === -1) {
            throw new InvalidMiddlewareException('Cannot check the middlewares: the process cannot fork.');
        }
        [$report, $channel] = $pair;

        if ($pid === 0) {
            fclose($report);
            fwrite($channel, self::createAll($kernelFactory, $config) . "\n");
            posix_kill(posix_getpid(), \SIGKILL);
            exit(1);
        }

        fclose($channel);
        $result = StartReport::read($report, $timeout);
        fclose($report);
        if ($result === null) {
            posix_kill($pid, \SIGKILL);
        }
        pcntl_waitpid($pid, $status);

        return $result ?? $this->timeoutReason($timeout);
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
}
