<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Mapper;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\DTO\LocationViewDTO;
use App\Waybills\Application\DTO\LocationViewDTOTransformer;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use Symfony\Component\Uid\Uuid;

final class LocationFormMapper
{
    public function __construct(private readonly LocationViewDTOTransformer $transformer = new LocationViewDTOTransformer())
    {
    }

    /** @return array{id: ?string, title: string, address: string, searchAddress: string, searchDetails: string, country: string, city: ?string, cityType: ?string, streetType: ?string, street: string, house: string, enterprise: ?string, latitude: ?float, longitude: ?float} */
    public function present(Location $location): array
    {
        return get_object_vars($this->view($location));
    }

    public function view(Location $location): LocationViewDTO
    {
        return $this->transformer->fromLocation($location);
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
        $enterprise = $enterprise ?? (isset($data['enterprise']) ? (string) $data['enterprise'] : null);

        return Location::fromInputArray([
            ...(array_key_exists('country', $data) ? ['country' => (string) ($data['country'] ?? '')] : []),
            ...(array_key_exists('city', $data) ? ['city' => $city] : []),
            ...(array_key_exists('cityType', $data) ? ['cityType' => $type] : []),
            ...(array_key_exists('street', $data) ? ['street' => (string) ($data['street'] ?? '')] : []),
            ...(array_key_exists('streetType', $data) ? ['streetType' => '' === $data['streetType'] ? null : $data['streetType']] : []),
            ...(array_key_exists('house', $data) ? ['house' => (string) ($data['house'] ?? '')] : []),
            ...(null !== $enterprise || array_key_exists('enterprise', $data) ? ['enterprise' => null === $enterprise || '' === $enterprise ? null : $enterprise] : []),
            ...(array_key_exists('latitude', $data) ? ['latitude' => $this->coordinate($data['latitude'])] : []),
            ...(array_key_exists('longitude', $data) ? ['longitude' => $this->coordinate($data['longitude'])] : []),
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
