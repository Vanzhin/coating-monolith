<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillRoutePreviewDTO
{
    /**
     * @param list<WaybillPreviewTripDTO>                                                                 $trips
     * @param list<array{index: int, location: array<string, mixed>, distance: int, enterprise: ?string}> $usedDestinations
     */
    public function __construct(
        public LocationViewDTO $departure,
        public array $trips,
        public array $usedDestinations,
    ) {
    }
}
