<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class VehicleDTO
{
    /** @param list<string> $fuelTypes */
    public function __construct(
        public string $id,
        public string $model,
        public string $registrationNumber,
        public array $fuelTypes,
        public int|float|null $consumptionRate,
        public ?int $odometer,
        public int|float|string|null $fuelRemaining,
        public LocationViewDTO $initialLocation,
        public string $defaultFuelType = '',
        public bool $occupied = false,
        public ?string $driverName = null,
        public ?LocationViewDTO $routeStartLocation = null,
        public ?\DateTimeImmutable $routeStartDate = null,
        public ?string $type = null,
        public ?int $suggestedWaybillNumber = null,
        public ?LocationViewDTO $currentLocation = null,
    ) {
    }
}
