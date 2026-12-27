<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\State;

interface Sorter
{
    /**
     * @param list<int> $items
     */
    public function sort(array $items): void;
}
