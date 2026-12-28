<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Util;

/**
 * @internal
 */
final class SharedRecord
{
    /**
     * @param resource $writer
     * @param resource $reader
     */
    private function __construct(private $writer, private $reader)
    {
    }

    public static function create(string $directory): ?self
    {
        $path = $directory . '/workerman.shared-' . bin2hex(random_bytes(8));
        $writer = @fopen($path, 'x+e');
        if ($writer === false) {
            return null;
        }

        $reader = @fopen($path, 'rne');
        @unlink($path);
        if ($reader === false || self::fileOf($reader) !== self::fileOf($writer)) {
            return null;
        }

        stream_set_write_buffer($writer, 0);
        stream_set_read_buffer($writer, 0);
        stream_set_read_buffer($reader, 0);

        return new self($writer, $reader);
    }

    public function write(string $line): void
    {
        fseek($this->writer, 0);
        fwrite($this->writer, $line . "\n");
    }

    public function read(int $bytes): string
    {
        return $this->lineOf($this->reader, $bytes);
    }

    public function readBack(int $bytes): string
    {
        return $this->lineOf($this->writer, $bytes);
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
     * @param resource $handle
     */
    private function lineOf($handle, int $bytes): string
    {
        fseek($handle, 0);

        return explode("\n", (string) fread($handle, max(1, $bytes)), 2)[0];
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
