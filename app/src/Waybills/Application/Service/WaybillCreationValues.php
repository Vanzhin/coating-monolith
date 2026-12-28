<?php

declare(strict_types=1);

namespace App\Waybills\Application\Service;

use App\Waybills\Application\DTO\RefuelingInputs;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Fuel;
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;

final readonly class WaybillCreationValues
{
    /**
     * @param list<\App\Waybills\Application\DTO\TripInput> $trips
     * @param list<WaybillPeriod>                           $absences
     */
    public function __construct(
        public WaybillPeriod $period,
        public ?Fuel $fuel,
        public array $trips,
        public ?RefuelingInputs $refuelings,
        public array $absences,
    ) {
    }
}
