<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Status;

/**
 * @internal
 * @phpstan-import-type Snapshot from StatusParser
 */
final readonly class StatusReport
{
    public const SCHEMA_VERSION = 1;

    /**
     * @param Snapshot|null $snapshot
     */
    private function __construct(
        public StatusState $state,
        private ?string $message,
        private ?array $snapshot,
    ) {
    }

    /**
     * @param Snapshot $snapshot
     */
    public static function running(array $snapshot): self
    {
        return new self(StatusState::Running, null, $snapshot);
    }

    public static function notRunning(string $message): self
    {
        return new self(StatusState::NotRunning, $message, null);
    }

    public static function error(string $message): self
    {
        return new self(StatusState::Error, $message, null);
    }

    public function toJson(): string
    {
        return \json_encode([
            'schema_version' => self::SCHEMA_VERSION,
            'state' => $this->state->value,
            'message' => $this->message,
            'master' => $this->snapshot['master'] ?? null,
            'summary' => $this->snapshot['summary'] ?? null,
            'workers' => $this->snapshot['workers'] ?? [],
            'exits' => $this->snapshot['exits'] ?? [],
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
    }
}
