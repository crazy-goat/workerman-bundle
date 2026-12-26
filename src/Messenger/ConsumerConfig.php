<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Messenger;

use CrazyGoat\WorkermanBundle\Exception\InvalidMessengerConfigException;

/**
 * @internal
 */
final readonly class ConsumerConfig
{
    /**
     * @param non-empty-list<string>    $transports
     * @param array<string, int|string|list<string>> $options
     */
    private function __construct(
        public int $index,
        public array $transports,
        public int $processes,
        public array $options,
    ) {
    }

    public function name(): string
    {
        return implode(',', $this->transports);
    }

    public static function isMemoryLimit(mixed $value): bool
    {
        return $value === null
            || (is_int($value) && $value > 0)
            || (is_string($value) && preg_match('/^[1-9]\d*\s*[kmgt]?b?$/i', $value) === 1);
    }

    /**
     * @param mixed[]      $entries
     * @param list<string> $receivers
     * @return list<self>
     * @throws InvalidMessengerConfigException
     */
    public static function listFromConfig(array $entries, array $receivers): array
    {
        $consumers = [];
        foreach (array_values($entries) as $index => $entry) {
            $consumers[] = self::fromEntry($index, is_array($entry) ? $entry : [], $receivers);
        }

        return $consumers;
    }

    /**
     * @param mixed[]      $entry
     * @param list<string> $receivers
     */
    private static function fromEntry(int $index, array $entry, array $receivers): self
    {
        $transports = self::names($index, 'transports', $entry['transports'] ?? []);
        if ($transports === []) {
            throw self::invalid($index, 'transports', 'at least one transport name');
        }

        foreach ($transports as $transport) {
            if (!in_array($transport, $receivers, true)) {
                throw new InvalidMessengerConfigException(self::unknownTransport($index, $transport, $receivers));
            }
        }

        $options = [];
        foreach (['limit' => 1, 'time_limit' => 1, 'failure_limit' => 1, 'sleep' => 0] as $key => $minimum) {
            if (isset($entry[$key])) {
                $options[str_replace('_', '-', $key)] = self::integer($index, $key, $entry[$key], $minimum);
            }
        }

        $memoryLimit = $entry['memory_limit'] ?? null;
        if (!self::isMemoryLimit($memoryLimit)) {
            throw self::invalid($index, 'memory_limit', 'a number of bytes or a value like "128M"');
        }
        if (is_int($memoryLimit) || is_string($memoryLimit)) {
            $options['memory-limit'] = (string) $memoryLimit;
        }

        $bus = $entry['bus'] ?? null;
        if (is_string($bus) && $bus !== '') {
            $options['bus'] = $bus;
        }

        $queues = self::names($index, 'queues', $entry['queues'] ?? []);
        if ($queues !== []) {
            $options['queues'] = $queues;
        }

        return new self($index, $transports, self::integer($index, 'processes', $entry['processes'] ?? 1, 0), $options);
    }

    /**
     * @param list<string> $receivers
     */
    public static function unknownTransport(int $index, string $transport, array $receivers): string
    {
        return sprintf(
            'Unknown transport "%s" in "workerman.messenger[%d].transports". Known transports: %s.',
            $transport,
            $index,
            $receivers === [] ? 'none, add them to "framework.messenger.transports"' : implode(', ', $receivers),
        );
    }

    /**
     * @return list<string>
     */
    private static function names(int $index, string $key, mixed $value): array
    {
        $names = [];
        foreach (is_array($value) ? $value : [$value] as $name) {
            if (!is_string($name) || $name === '') {
                throw self::invalid($index, $key, 'a list of names that are not empty');
            }
            $names[] = $name;
        }

        return $names;
    }

    private static function integer(int $index, string $key, mixed $value, int $minimum): int
    {
        if (!is_int($value) || $value < $minimum) {
            throw self::invalid($index, $key, sprintf('an integer of at least %d (use "%%env(int:NAME)%%" for an env var)', $minimum));
        }

        return $value;
    }

    private static function invalid(int $index, string $key, string $expected): InvalidMessengerConfigException
    {
        return new InvalidMessengerConfigException(sprintf('"workerman.messenger[%d].%s" must be %s.', $index, $key, $expected));
    }
}
