<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Mapper;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use Symfony\Component\Uid\Uuid;

final class LocationFormMapper
{
    /** @return array{id: ?string, title: string, searchAddress: string, searchDetails: string, country: string, city: ?string, cityType: ?string, street: string, house: string, enterprise: ?string, latitude: ?float, longitude: ?float} */
    public function present(Location $location): array
    {
        $address = implode(', ', array_filter([$location->street, $location->house], static fn (string $value): bool => '' !== $value));
        $details = implode(', ', array_filter([$location->city?->toString(), $location->country, $location->enterprise], static fn (?string $value): bool => null !== $value && '' !== $value));

        return [
            'title' => $location->title(),
            'searchAddress' => '' === $address ? $location->toString() : $address,
            'searchDetails' => '' === $address ? ($location->enterprise ?? '') : $details,
            ...$location->jsonSerialize(),
            'city' => $location->city?->name,
            'cityType' => $location->city?->type?->value,
        ];
    }

    public function fromArray(mixed $data, ?string $enterprise = null): Location
    {
        $data = is_array($data) ? $data : [];
        $id = $data['id'] ?? null;
        if (null !== $id && '' !== $id && (!is_string($id) || !Uuid::isValid($id))) {
            throw new AppException('Некорректный идентификатор точки маршрута.');
        }
        $city = $data['city'] ?? null;
        $type = $data['cityType'] ?? null;
        $type = '' === $type ? null : $type;
        if (null !== $type && (!is_string($type) || null === SettlementType::tryFrom($type))) {
            throw new AppException('Некорректный тип населённого пункта.');
        }
        if (null !== $type && null !== $city && '' !== $city) {
            $city = is_array($city) ? [...$city, 'type' => $type] : ['name' => $city, 'type' => $type];
        }

        $enterprise = $enterprise ?? (isset($data['enterprise']) ? (string) $data['enterprise'] : null);

        return Location::fromArray([
            'country' => (string) ($data['country'] ?? Location::DEFAULT_COUNTRY),
            'city' => $city,
            'street' => (string) ($data['street'] ?? ''),
            'house' => (string) ($data['house'] ?? ''),
            'enterprise' => null === $enterprise || '' === $enterprise ? null : $enterprise,
            'latitude' => $this->coordinate($data['latitude'] ?? null),
            'longitude' => $this->coordinate($data['longitude'] ?? null),
            'id' => null === $id || '' === $id ? null : $id,
        ]);
    }

    private function coordinate(mixed $value): ?float
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (!is_numeric($value) || !is_finite((float) $value)) {
            throw new AppException('Укажите корректные координаты.');
        }

        return (float) $value;
    }
}
