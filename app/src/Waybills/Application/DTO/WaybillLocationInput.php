<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillLocationInput
{
    /** @param list<string> $providedFields */
    public function __construct(
        public ?string $id,
        public bool $linked,
        public string $seenAddress,
        public ?string $country,
        public ?string $city,
        public ?string $cityType,
        public ?string $streetType,
        public ?string $street,
        public ?string $house,
        public ?string $enterprise,
        public ?string $latitude,
        public ?string $longitude,
        public array $providedFields,
    ) {
    }
}
