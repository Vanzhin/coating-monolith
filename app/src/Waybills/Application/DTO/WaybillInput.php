<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillInput
{
    /**
     * @param list<WaybillRefuelingInput>|null $refuelings
     * @param list<WaybillPeriodInput>         $absences
     * @param list<WaybillTripInput>           $trips
     */
    public function __construct(
        public WaybillPeriodInput $period,
        public ?int $odometerEnd,
        public ?WaybillFuelInput $fuel,
        public bool $routePresent,
        public ?array $refuelings,
        public array $absences,
        public ?int $number,
        public array $trips,
        public string $fuelType = '',
    ) {
    }
}
