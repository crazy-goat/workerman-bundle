<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Util\LogFilePath;
use CrazyGoat\WorkermanBundle\Worker\MasterWorker;

/**
 * @internal
 */
final class StartCheck
{
    /**
     * @param mixed[] $config
     */
    public static function refusal(#[\SensitiveParameter] array $config): ?string
    {
        if (MasterWorker::commandWord() === '') {
            return null;
        }

        return MasterAccess::denial(\is_string($config['pid_file'] ?? null) ? $config['pid_file'] : '');
    }

    /**
     * @throws \RuntimeException
     */
    public static function assertLogFile(mixed $logFile): void
    {
        if (\is_string($logFile) && LogFilePath::isStreamPath($logFile)) {
            throw new \RuntimeException(\sprintf(
                'The "log_file" option cannot be a stream path "%s". Run the server in the foreground to send logs to stdout, or use a regular file.',
                $logFile,
            ));
        }
    }
}
