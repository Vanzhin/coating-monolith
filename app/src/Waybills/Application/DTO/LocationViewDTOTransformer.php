<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

use App\Waybills\Domain\Aggregate\Route\Location;

final class LocationViewDTOTransformer
{
    public function fromLocation(Location $location): LocationViewDTO
    {
        $street = null === $location->streetType ? $location->street : $location->streetType->abbreviation().' '.$location->street;
        $house = null === $location->streetType || '' === $location->house ? $location->house : 'д. '.$location->house;
        $address = implode(', ', array_filter([$street, $house], static fn (string $value): bool => '' !== $value));
        $details = implode(', ', array_filter([$location->city?->toString(), $location->country, $location->enterprise], static fn (?string $value): bool => null !== $value && '' !== $value));

        return new LocationViewDTO(
            null === $location->id ? null : (string) $location->id,
            $location->title(), $location->toString(),
            '' === $address ? $location->toString() : $address,
            '' === $address ? ($location->enterprise ?? '') : $details,
            $location->country, $location->city?->name, $location->city?->type?->value,
            $location->streetType?->value, $location->street, $location->house, $location->enterprise,
            $location->latitude, $location->longitude,
        );
    }
}
