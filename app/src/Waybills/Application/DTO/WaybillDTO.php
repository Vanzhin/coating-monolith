<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillDTO
{
    /**
     * @param list<string>                   $fuelTypes
     * @param list<WaybillTripDetailsDTO>    $trips
     * @param list<WaybillRefuelingInput>    $refuelings
     * @param list<WaybillPeriodInput>       $absences
     * @param array<string, LocationViewDTO> $locations
     * @param list<string>                   $refueledFuelTypes
     */
    public function __construct(
        public string $id,
        public string $vehicleId,
        public int $version,
        public int $number,
        public bool $locked,
        public ?string $editError,
        public int $odometerStart,
        public ?int $odometerEnd,
        public string $fuelStart,
        public int|float|null $fuelRemaining,
        public ?string $fuelType,
        public int|float|null $legacyRefuelingTotal,
        public int|float|null $consumptionRate,
        public string $vehicleModel,
        public ?string $vehicleType,
        public string $registrationNumber,
        public ?string $driverName,
        public array $fuelTypes,
        public string $defaultFuelType,
        public LocationViewDTO $departure,
        public ?\DateTimeImmutable $predecessorDate,
        public WaybillPeriodInput $period,
        public array $trips,
        public array $refuelings,
        public array $absences,
        public array $locations = [],
        public ?string $driverShortName = null,
        public ?string $licenseNumber = null,
        public ?\DateTimeImmutable $licenseIssuedAt = null,
        public ?string $snils = null,
        public ?int $distance = null,
        public ?string $fuelRefilled = null,
        public ?string $fuelConsumed = null,
        public ?float $fuelByNorm = null,
        public array $refueledFuelTypes = [],
        public ?string $fuelSaved = null,
        public ?string $fuelExcess = null,
    ) {
    }
}
