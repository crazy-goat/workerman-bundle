<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\State;

final readonly class ReadonlyHolder
{
    /** @var \ArrayObject<int, string> */
    public \ArrayObject $items;

    public function __construct(public ?object $inner = null)
    {
        $this->items = new \ArrayObject(['first']);
    }

    public function add(string $item): void
    {
        $this->items[] = $item;
    }
}
