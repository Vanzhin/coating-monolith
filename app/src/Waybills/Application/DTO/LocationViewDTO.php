<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class LocationViewDTO
{
    public function __construct(
        public ?string $id,
        public string $title,
        public string $address,
        public string $searchAddress,
        public string $searchDetails,
        public string $country,
        public ?string $city,
        public ?string $cityType,
        public ?string $streetType,
        public string $street,
        public string $house,
        public ?string $enterprise,
        public ?float $latitude,
        public ?float $longitude,
    ) {
    }
}
