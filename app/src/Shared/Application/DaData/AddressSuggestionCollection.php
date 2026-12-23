<?php

declare(strict_types=1);

namespace App\Shared\Application\DaData;

/** @implements \IteratorAggregate<int, AddressSuggestion> */
final readonly class AddressSuggestionCollection implements \IteratorAggregate, \Countable
{
    /** @var list<AddressSuggestion> */
    private array $items;

    public function __construct(AddressSuggestion ...$items)
    {
        $this->items = array_values($items);
    }

    public function getIterator(): \Traversable
    {
        yield from $this->items;
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function isEmpty(): bool
    {
        return [] === $this->items;
    }

    public function first(): ?AddressSuggestion
    {
        return $this->items[0] ?? null;
    }
}
