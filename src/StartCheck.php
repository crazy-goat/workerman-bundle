<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Exception\CacheWarmupException;
use CrazyGoat\WorkermanBundle\Exception\UnixSocketException;
use CrazyGoat\WorkermanBundle\Exception\UnusableRuntimePathException;
use CrazyGoat\WorkermanBundle\Util\LogFilePath;
use CrazyGoat\WorkermanBundle\Worker\ConnectionLimit;
use CrazyGoat\WorkermanBundle\Worker\ExecutionTimeLimit;
use CrazyGoat\WorkermanBundle\Worker\ListenScheme;
use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use CrazyGoat\WorkermanBundle\Worker\ProxyProtocol;
use CrazyGoat\WorkermanBundle\Worker\SocketContext;
use CrazyGoat\WorkermanBundle\Worker\UnixSocketWorker;
use Workerman\Connection\TcpConnection;

/**
 * @internal
 */
final class StartCheck
{
    /**
     * @param mixed[] $config
     */
    public static function refusal(#[\SensitiveParameter] array $config, string $projectDir): ?string
    {
        $command = MasterWorker::commandWord();
        if ($command === '') {
            return null;
        }

        $starts = $command === 'start' || $command === 'restart';
        $denial = MasterAccess::denial(\is_string($config['pid_file'] ?? null) ? $config['pid_file'] : '', $starts);
        if ($denial !== null || $command !== 'restart') {
            return $denial;
        }

        try {
            self::assertServers($config, $projectDir);
        } catch (UnixSocketException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * @throws CacheWarmupException
     */
    public static function assertCachedConfigIsEnough(CacheWarmupException $failure, ConfigLoader $configLoader): void
    {
        if (!MasterWorker::controlsRunningServer() || !$configLoader->isCached()) {
            throw $failure;
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function applyMaxSendBufferSize(mixed $size): void
    {
        $size = self::maxSendBufferSize($size);
        if ($size !== null) {
            TcpConnection::$defaultMaxSendBufferSize = $size;
        }
    }

    /**
     * @param mixed[] $config
     * @throws \InvalidArgumentException
     * @throws UnixSocketException
     */
    public static function assertServers(#[\SensitiveParameter] array $config, string $projectDir): void
    {
        self::maxSendBufferSize($config['max_send_buffer_size'] ?? null);
        self::assertLogFile($config['log_file'] ?? null);

        $user = \is_string($config['user'] ?? null) ? $config['user'] : null;
        $group = \is_string($config['group'] ?? null) ? $config['group'] : null;
        foreach (\is_array($config['servers'] ?? null) ? $config['servers'] : [] as $server) {
            if (\is_array($server)) {
                self::assertServer($server, $projectDir, $user, $group);
            }
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function maxSendBufferSize(mixed $size): ?int
    {
        if ($size === null) {
            return null;
        }

        if (!\is_int($size) || $size < SocketContext::MIN_SEND_BUFFER_SIZE) {
            throw new \InvalidArgumentException(\sprintf(
                'The "max_send_buffer_size" option must be an integer of at least %d bytes or null, got %s.',
                SocketContext::MIN_SEND_BUFFER_SIZE,
                \var_export($size, true),
            ));
        }

        return $size;
    }

    /**
     * @throws UnusableRuntimePathException
     */
    public static function assertLogFile(mixed $logFile): void
    {
        if (\is_string($logFile) && LogFilePath::isStreamPath($logFile)) {
            throw new UnusableRuntimePathException(\sprintf(
                'The "log_file" option cannot be a stream path "%s". Run the server in the foreground to send logs to stdout, or use a regular file.',
                $logFile,
            ));
        }
    }

    /**
     * @param mixed[] $server
     */
    private static function assertServer(#[\SensitiveParameter] array $server, string $projectDir, ?string $user, ?string $group): void
    {
        $listen = \is_string($server['listen'] ?? null) ? $server['listen'] : '';
        $name = \is_string($server['name'] ?? null) ? $server['name'] : '';
        $scheme = ListenScheme::fromListen($listen);
        $scheme->assertValidAddress($listen, $name);

        SocketContext::fromServerConfig($scheme, $server, $user, $group);
        ExecutionTimeLimit::fromConfig($server['max_execution_time'] ?? null, $name);
        ProxyProtocol::fromConfig($server['proxy_protocol'] ?? null, $scheme, $name);
        ConnectionLimit::maxFromConfig($server['max_connections'] ?? null, $name);

        if ($scheme === ListenScheme::HttpUnix) {
            $path = PharHelper::resolveRuntimePath(\substr($listen, \strlen($scheme->value . '://')), $projectDir);
            UnixSocketWorker::parseOptions($path, $server);
            UnixSocketWorker::assertSocketLocation($path);
        }
    }
}
