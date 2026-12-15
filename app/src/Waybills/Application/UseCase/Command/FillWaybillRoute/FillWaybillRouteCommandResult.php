<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\FillWaybillRoute;

use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Route;

/**
 * Результат автоподбора для серверного рендера формы: маршрут/ошибка плюс фактические
 * использованные направления, уже в позициях полного подписанного снимка настроек.
 */
final readonly class FillWaybillRouteCommandResult
{
    /**
     * @param list<array{index: int, destination: Destination}> $usedDestinations
     */
    private function __construct(
        private ?Route $route,
        private ?string $error,
        private array $usedDestinations,
    ) {
    }

    /** @param list<array{index: int, destination: Destination}> $usedDestinations */
    public static function success(Route $route, array $usedDestinations): self
    {
        return new self($route, null, $usedDestinations);
    }

    public static function failure(string $error): self
    {
        return new self(null, $error, []);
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

    /** @return list<array{index: int, destination: Destination}> */
    public function usedDestinations(): array
    {
        return $this->usedDestinations;
    }
}
