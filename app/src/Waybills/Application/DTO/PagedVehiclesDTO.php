<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class PagedVehiclesDTO
{
    /** @param list<VehicleListItem> $items */
    public function __construct(public array $items, public int $total)
    {
    }
}
