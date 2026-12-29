<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillDestinationDTO
{
    public function __construct(
        public LocationViewDTO $location,
        public int $distance,
        public ?string $enterprise,
    ) {
    }
}
