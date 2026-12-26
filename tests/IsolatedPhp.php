<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

final class IsolatedPhp
{
    private const REQUIRED = ['pcntl', 'posix'];

    /** @var list<string>|null */
    private static ?array $loadedWithoutIni = null;

    /**
     * @param list<string> $also lower-case names of more extensions that the script needs
     * @return list<string>
     */
    public static function command(array $also = []): array
    {
        $extensionDir = (string) ini_get('extension_dir');
        $required = [...self::REQUIRED, ...$also];
        $loadedHere = array_values(array_filter($required, extension_loaded(...)));

        if (getenv('WMB_SUBPROCESS_COVERAGE_DIR') !== false && extension_loaded('pcov')) {
            $required[] = 'pcov';
            $loadedHere[] = 'pcov';
        }

        $command = [PHP_BINARY, '-n', '-d', 'extension_dir=' . $extensionDir];

        foreach (self::extensionsToLoad($required, $loadedHere, self::loadedWithoutIni($extensionDir)) as $extension) {
            $command[] = '-d';
            $command[] = 'extension=' . $extension;
        }

        if (\in_array('pcov', $required, true)) {
            $command[] = '-d';
            $command[] = 'pcov.enabled=1';
            $command[] = '-d';
            $command[] = 'pcov.directory=' . \dirname(__DIR__) . '/src';
        }

        return $command;
    }

    /**
     * @param list<string> $required
     * @param list<string> $loadedHere
     * @param list<string> $loadedWithoutIni
     * @return list<string>
     */
    public static function extensionsToLoad(array $required, array $loadedHere, array $loadedWithoutIni): array
    {
        return array_values(array_filter(
            $required,
            static fn(string $extension): bool => \in_array($extension, $loadedHere, true) && !\in_array($extension, $loadedWithoutIni, true),
        ));
    }

    /**
     * @return list<string>
     */
    private static function loadedWithoutIni(string $extensionDir): array
    {
        if (self::$loadedWithoutIni !== null) {
            return self::$loadedWithoutIni;
        }

        $process = proc_open(
            [PHP_BINARY, '-n', '-d', 'extension_dir=' . $extensionDir, '-r', 'echo json_encode(get_loaded_extensions());'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (!\is_resource($process)) {
            throw new \RuntimeException('Unable to start PHP to probe its extensions.');
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $loaded = json_decode($output, true);
        if (!\is_array($loaded)) {
            throw new \RuntimeException('Unable to read the extension list of `php -n`: ' . $output);
        }

        return self::$loadedWithoutIni = array_values(array_map(static fn(mixed $name): string => strtolower((string) $name), $loaded));
    }
}
