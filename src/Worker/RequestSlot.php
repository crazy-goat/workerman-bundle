<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Util\SharedRecord;
use Workerman\Connection\TcpConnection;

/**
 * @internal
 * @see docs/configuration.md#hard-execution-time
 */
final class RequestSlot
{
    private const IDLE = '00000000000000000000';

    private const LABEL_BYTES = 200;

    private const RECORD_BYTES = 256;

    private int $sequence = 0;

    private int $owner = 0;

    private function __construct(private readonly SharedRecord $record)
    {
    }

    public static function create(string $directory): ?self
    {
        $record = SharedRecord::create($directory);

        return $record instanceof SharedRecord ? new self($record) : null;
    }

    public function closeWriter(): void
    {
        $this->record->closeWriter();
    }

    public function closeReader(): void
    {
        $this->record->closeReader();
    }

    /**
     * @param callable(TcpConnection, Request): mixed $handler
     */
    public function wrap(callable $handler): \Closure
    {
        $this->owner = (int) getmypid();

        return function (TcpConnection $connection, Request $request) use ($handler): void {
            $label = substr($request->method() . ' ' . $request->path(), 0, self::LABEL_BYTES);
            $this->write(sprintf('%020d %s', ++$this->sequence, str_replace("\n", ' ', $label)));
            try {
                $handler($connection, $request);
            } finally {
                $this->write(self::IDLE);
            }
        };
    }

    /**
     * @return array{int, string}
     */
    public function read(): array
    {
        $line = $this->record->read(self::RECORD_BYTES);
        $label = (string) preg_replace('/[^\x20-\x7E]/', '?', substr($line, 21, self::LABEL_BYTES));

        return [(int) substr($line, 0, 20), $label];
    }

    private function write(string $record): void
    {
        if (getmypid() === $this->owner) {
            $this->record->write($record);
        }
    }
}
