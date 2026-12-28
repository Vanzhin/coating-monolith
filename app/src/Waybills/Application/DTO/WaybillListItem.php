<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillListItem
{
    public function __construct(
        public string $id,
        public int $number,
        public string $periodFrom,
        public string $periodTo,
        public int $tripCount,
        public int $distance,
        public string $vehicleModel,
        public string $vehicleRegistrationNumber,
        public bool $locked,
    ) {
    }
}
