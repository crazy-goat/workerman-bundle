<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Util;

/**
 * @internal
 */
final class LaunchState
{
    private static self $captured;

    /**
     * @param array<string, string> $environment
     * @param list<string>          $argv
     */
    private function __construct(public readonly array $environment, public readonly array $argv, public readonly string $directory)
    {
    }

    public static function capture(): void
    {
        $directory = getcwd();
        $argv = $_SERVER['argv'] ?? null;
        if (!isset(self::$captured) && $directory !== false && \is_array($argv)) {
            self::$captured = new self(getenv(), array_values(array_filter($argv, \is_string(...))), $directory);
        }
    }

    public static function get(): ?self
    {
        return self::$captured ?? null;
    }
}
