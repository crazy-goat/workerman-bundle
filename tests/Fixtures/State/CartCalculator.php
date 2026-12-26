<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\State;

final class CartCalculator extends CountingBase
{
    use RemembersTenant;

    /** @var array<string, string> */
    private array $items = [];
    private ?string $discount = null;
    private readonly string $currency;
    private int $onlyInConstructor;
    private ?object $lazy = null;
    private ?object $logger = null;
    /** @var list<object> */
    private array $setterOnly = [];
    private static int $calls = 0;

    public function __construct(private ?\Countable $dependency = null, public readonly ?object $other = null)
    {
        $this->currency = 'PLN';
        $this->onlyInConstructor = $other instanceof \Countable ? $other->count() : 1;
    }

    public function add(string $item): void
    {
        $this->items[$this->key($item)] = $item;
        ++self::$calls;
        $this->lazy ??= new \stdClass();
    }

    public function discount(string $code): bool
    {
        if ($this->discount === $code || $this->dependency?->count() === \strlen($code)) {
            return false;
        }
        $this->discount
            = $code;

        return $this->onlyInConstructor === 1 && $this->logger !== null;
    }

    public function setLogger(object $logger): void
    {
        $this->logger = $logger;
    }

    public function register(object $item): void
    {
        \array_unshift($this->setterOnly, $item);
    }

    /**
     * @return array{string, int, object|null}
     */
    public function state(): array
    {
        return [$this->currency, \count($this->items) + \count($this->setterOnly), $this->lazy];
    }

    private function key(string $item): string
    {
        return $item;
    }
}
