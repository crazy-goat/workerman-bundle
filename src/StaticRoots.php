<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

/**
 * @internal
 */
final class StaticRoots
{
    /**
     * @param mixed[] $config
     * @return list<string>
     */
    public static function fromConfig(#[\SensitiveParameter] array $config): array
    {
        $roots = \is_array($config['static_roots'] ?? null) ? $config['static_roots'] : [];
        foreach (\is_array($config['servers'] ?? null) ? $config['servers'] : [] as $server) {
            if (\is_array($server) && ($server['serve_files'] ?? false) && \is_string($server['root_dir'] ?? null)) {
                $roots[] = \rtrim($server['root_dir'], '/');
            }
        }

        return \array_values(\array_filter(
            $roots,
            static fn(mixed $root): bool => \is_string($root) && !\str_starts_with($root, 'phar://'),
        ));
    }

    /**
     * @param list<string> $roots
     */
    public static function hasEmptyRoot(array $roots): bool
    {
        foreach ($roots as $root) {
            if (\trim($root, " \n\r\t\v\0/") === '' || (!\str_contains($root, "\0") && \realpath($root) === \DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }
}
