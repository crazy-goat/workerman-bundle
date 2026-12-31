<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Parallel;

final readonly class Chunk
{
    /**
     * @param list<string> $files
     * @param list<string> $methods
     */
    public function __construct(public array $files, public int $seconds, public array $methods = [], public bool $alone = false)
    {
    }

    /**
     * @return list<string>
     */
    public function arguments(): array
    {
        return $this->methods === []
            ? $this->files
            : ['--filter', '/::(' . implode('|', $this->methods) . ')( |$)/', ...$this->files];
    }

    public function label(): string
    {
        return implode(' ', $this->files) . ($this->methods === [] ? '' : ' (' . implode(', ', $this->methods) . ')');
    }
}
