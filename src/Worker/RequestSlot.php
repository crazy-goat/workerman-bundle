<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Http\Request;
use Workerman\Connection\TcpConnection;

/**
 * @internal
 * @see docs/configuration.md#hard-execution-time
 */
final class RequestSlot
{
    private const IDLE = "00000000000000000000\n";

    private const LABEL_BYTES = 200;

    private const RECORD_BYTES = 256;

    private int $sequence = 0;

    private int $owner = 0;

    /**
     * @param resource $writer
     * @param resource $reader
     */
    private function __construct(private $writer, private $reader)
    {
    }

    public static function create(string $directory): ?self
    {
        $path = $directory . '/workerman.request-' . bin2hex(random_bytes(8));
        $writer = @fopen($path, 'x+');
        if ($writer === false) {
            return null;
        }

        $reader = @fopen($path, 'rn');
        @unlink($path);
        if ($reader === false || self::fileOf($reader) !== self::fileOf($writer)) {
            return null;
        }

        stream_set_write_buffer($writer, 0);
        stream_set_read_buffer($reader, 0);

        return new self($writer, $reader);
    }

    public function closeWriter(): void
    {
        fclose($this->writer);
    }

    public function closeReader(): void
    {
        fclose($this->reader);
    }

    /**
     * @param callable(TcpConnection, Request): mixed $handler
     */
    public function wrap(callable $handler): \Closure
    {
        $this->owner = (int) getmypid();

        return function (TcpConnection $connection, Request $request) use ($handler): void {
            $label = substr($request->method() . ' ' . $request->path(), 0, self::LABEL_BYTES);
            $this->write(sprintf("%020d %s\n", ++$this->sequence, $label));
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
        fseek($this->reader, 0);
        $line = explode("\n", (string) fread($this->reader, self::RECORD_BYTES), 2)[0];
        $label = (string) preg_replace('/[^\x20-\x7E]/', '?', substr($line, 21, self::LABEL_BYTES));

        return [(int) substr($line, 0, 20), $label];
    }

    private function write(string $record): void
    {
        if (getmypid() === $this->owner) {
            fseek($this->writer, 0);
            fwrite($this->writer, $record);
        }
    }

    /**
     * @param resource $handle
     * @return array{int, int}
     */
    private static function fileOf($handle): array
    {
        $stat = fstat($handle);

        return $stat === false ? [0, 0] : [$stat['dev'], $stat['ino']];
    }
}
