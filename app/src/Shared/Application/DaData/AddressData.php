<?php

declare(strict_types=1);

namespace App\Shared\Application\DaData;

use App\Shared\Domain\Aggregate\Collection\StringCollection;

final readonly class AddressData
{
    public function __construct(
        public ?string $country = null,
        public ?AddressPart $region = null,
        public ?AddressPart $area = null,
        public ?AddressPart $subArea = null,
        public ?AddressPart $city = null,
        public ?AddressPart $cityDistrict = null,
        public ?AddressPart $settlement = null,
        public ?AddressPart $planningStructure = null,
        public ?AddressPart $street = null,
        public ?AddressPart $stead = null,
        public ?AddressPart $house = null,
        public ?AddressPart $block = null,
        public ?AddressPart $flat = null,
        public ?AddressPart $room = null,
        public ?string $sourceId = null,
        public ?string $sourceLevel = null,
        public StringCollection $unmappedParts = new StringCollection(),
        public ?float $latitude = null,
        public ?float $longitude = null,
    ) {
    }
}
