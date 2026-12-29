<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillTripDetailsDTO
{
    public function __construct(
        public WaybillPreviewTripDTO $trip,
        public LocationViewDTO $departure,
        public int $odometerStart,
        public int $odometerEnd,
        public ?string $enterprise,
    ) {
    }
}
