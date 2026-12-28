<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use Workerman\Events\Event;
use Workerman\Events\Select;
use Workerman\Worker;

/**
 * @internal
 * @see docs/http-server.md#file-descriptors
 */
final readonly class DescriptorLimit
{
    private const SELECT_CEILING = 1024;

    /**
     * @param list<mixed[]> $servers
     * @return list<string>
     */
    public static function startWarnings(#[\SensitiveParameter] array $servers): array
    {
        $limits = \posix_getrlimit();
        $loop = Worker::$eventLoopClass ?? (\extension_loaded('event') ? Event::class : Select::class);

        return self::warnings($servers, \is_array($limits) ? ($limits['soft openfiles'] ?? null) : null, $loop === Select::class);
    }

    /**
     * @param list<mixed[]> $servers
     * @return list<string>
     */
    public static function warnings(#[\SensitiveParameter] array $servers, mixed $openFiles, bool $select): array
    {
        $warnings = [];
        foreach ($servers as $server) {
            $max = $server['max_connections'] ?? null;
            if (!\is_int($max)) {
                continue;
            }

            $start = \sprintf('[WARN] The server "%s": "max_connections" is %d', \is_string($server['name'] ?? null) ? $server['name'] : '', $max);
            if (\is_int($openFiles) && $max >= $openFiles) {
                $warnings[] = \sprintf('%s, but a worker can open only %d files (ulimit -n). Lower "max_connections" or raise the limit. See docs/http-server.md#file-descriptors.', $start, $openFiles);
            }
            if ($select && $max >= self::SELECT_CEILING) {
                $warnings[] = \sprintf('%s, but the "select" event loop cannot watch a file descriptor with the number %d or higher. Use the "event" loop (ext-event) or lower "max_connections". See docs/http-server.md#file-descriptors.', $start, self::SELECT_CEILING);
            }
        }

        return $warnings;
    }
}
