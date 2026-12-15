<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Service;

use App\Waybills\Domain\Aggregate\Route\Route;

final readonly class WaybillRouteFillResult
{
    /**
     * @param list<int>|null $usedDirections null — достоверного результата нет; список — индексы
     *                                       ограниченного пула, по которым реально созданы новые пары
     */
    private function __construct(
        private ?Route $route,
        private ?string $error,
        private ?array $usedDirections,
    ) {
    }

    /** @param list<int> $usedDirections */
    public static function success(Route $route, array $usedDirections = []): self
    {
        return new self($route, null, $usedDirections);
    }

    public static function failure(string $error): self
    {
        return new self(null, $error, null);
    }

    public function isSuccessful(): bool
    {
        return null !== $this->route;
    }

    public function route(): ?Route
    {
        return $this->route;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    /** @return list<int>|null */
    public function usedDirections(): ?array
    {
        return $this->usedDirections;
    }
}
