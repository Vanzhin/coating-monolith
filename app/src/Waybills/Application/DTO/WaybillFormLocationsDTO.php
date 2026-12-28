<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillFormLocationsDTO
{
    /**
     * @param array<string, LocationViewDTO>                                  $locations
     * @param array<string, string>                                           $proofs
     * @param array<string, bool>                                             $permissions
     * @param list<array{value: string, label: string, abbreviation: string}> $settlementTypes
     */
    public function __construct(public array $locations, public array $proofs, public array $permissions, public array $settlementTypes)
    {
    }
}
