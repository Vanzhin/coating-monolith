<?php

declare(strict_types=1);

namespace App\Shared\Application\DaData;

/** @implements \IteratorAggregate<int, PartySuggestion> */
final readonly class PartySuggestionCollection implements \IteratorAggregate, \Countable
{
    /** @var list<PartySuggestion> */
    private array $items;

    public function __construct(PartySuggestion ...$items)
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

    public function first(): ?PartySuggestion
    {
        return $this->items[0] ?? null;
    }
}
