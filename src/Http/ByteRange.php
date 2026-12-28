<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http;

/**
 * @internal
 */
final readonly class ByteRange
{
    private function __construct(
        public int $offset,
        public int $length,
    ) {
    }

    /**
     * @param list<string> $validators
     */
    public static function of(Request $request, int $size, array $validators): ?self
    {
        $range = $request->header('range');
        if (!\is_string($range) || preg_match('/^bytes=(\d*)-(\d*)$/iD', trim($range), $match) !== 1) {
            return null;
        }

        $ifRange = $request->header('if-range');
        if ($ifRange !== null && !\in_array($ifRange, $validators, true)) {
            return null;
        }

        [, $first, $last] = $match;
        if ($first === '') {
            return self::suffix($last, $size);
        }

        if ($last !== '' && self::isBelow($last, $first)) {
            return null;
        }

        return self::between((int) $first, $last === '' ? $size - 1 : min((int) $last, $size - 1), $size);
    }

    public function isSatisfiable(): bool
    {
        return $this->length > 0;
    }

    private static function suffix(string $length, int $size): ?self
    {
        if ($length === '' || ($size === 0 && ltrim($length, '0') !== '')) {
            return null;
        }

        return self::between(max(0, $size - (int) $length), $size - 1, $size);
    }

    private static function isBelow(string $number, string $other): bool
    {
        [$number, $other] = [ltrim($number, '0'), ltrim($other, '0')];

        return (\strlen($number) <=> \strlen($other) ?: strcmp($number, $other)) < 0;
    }

    private static function between(int $first, int $last, int $size): self
    {
        return $first < $size && $first <= $last ? new self($first, $last - $first + 1) : new self(0, 0);
    }
}
