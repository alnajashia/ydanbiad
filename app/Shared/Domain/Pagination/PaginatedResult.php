<?php

namespace App\Shared\Domain\Pagination;

use ArrayIterator;
use Countable;
use InvalidArgumentException;
use IteratorAggregate;
use JsonSerializable;
use Traversable;

/**
 * Framework-independent pagination result (BE-001).
 *
 * Domain repository contracts return this instead of Laravel's
 * LengthAwarePaginator, so the Domain layer has no Illuminate
 * dependency. Infrastructure builds it from an Eloquent paginator;
 * Presentation converts it back (PaginatorAdapter) when a Laravel
 * paginator is needed for resource responses, preserving the exact
 * data/links/meta API shape.
 *
 * @template T
 *
 * @implements IteratorAggregate<int, T>
 */
final readonly class PaginatedResult implements Countable, IteratorAggregate, JsonSerializable
{
    /** @var list<T> */
    public array $items;

    /**
     * @param  array<int, T>  $items  Items of the current page.
     */
    public function __construct(
        array $items,
        public int $total,
        public int $perPage,
        public int $currentPage,
    ) {
        if ($perPage < 1) {
            throw new InvalidArgumentException('perPage must be at least 1.');
        }

        if ($total < 0) {
            throw new InvalidArgumentException('total must not be negative.');
        }

        if ($currentPage < 1) {
            throw new InvalidArgumentException('currentPage must be at least 1.');
        }

        $this->items = array_values($items);
    }

    /** @return list<T> */
    public function items(): array
    {
        return $this->items;
    }

    public function total(): int
    {
        return $this->total;
    }

    public function perPage(): int
    {
        return $this->perPage;
    }

    public function currentPage(): int
    {
        return $this->currentPage;
    }

    public function lastPage(): int
    {
        return max(1, (int) ceil($this->total / $this->perPage));
    }

    public function firstItem(): ?int
    {
        return $this->items === [] ? null : ($this->currentPage - 1) * $this->perPage + 1;
    }

    public function lastItem(): ?int
    {
        $first = $this->firstItem();

        return $first === null ? null : $first + count($this->items) - 1;
    }

    public function hasMorePages(): bool
    {
        return $this->currentPage < $this->lastPage();
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    public function isNotEmpty(): bool
    {
        return $this->items !== [];
    }

    public function count(): int
    {
        return count($this->items);
    }

    /**
     * @template U
     *
     * @param  callable(T): U  $callback
     * @return self<U>
     */
    public function map(callable $callback): self
    {
        return new self(
            items: array_map($callback, $this->items),
            total: $this->total,
            perPage: $this->perPage,
            currentPage: $this->currentPage,
        );
    }

    /** @return Traversable<int, T> */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->items);
    }

    /**
     * @return array{current_page: int, data: list<T>, from: ?int, last_page: int, per_page: int, to: ?int, total: int}
     */
    public function toArray(): array
    {
        return [
            'current_page' => $this->currentPage,
            'data' => $this->items,
            'from' => $this->firstItem(),
            'last_page' => $this->lastPage(),
            'per_page' => $this->perPage,
            'to' => $this->lastItem(),
            'total' => $this->total,
        ];
    }

    /** @return array{current_page: int, data: list<T>, from: ?int, last_page: int, per_page: int, to: ?int, total: int} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
