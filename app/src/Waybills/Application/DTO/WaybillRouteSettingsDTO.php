<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillRouteSettingsDTO
{
    /** @param list<WaybillDestinationDTO> $destinations */
    public function __construct(
        public ?LocationViewDTO $base,
        public array $destinations,
    ) {
    }
}
