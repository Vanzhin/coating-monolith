<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Mapper;

use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\UseCase\Query\GetOwnDriverProfile\GetOwnDriverProfileQueryResult;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;

final class DriverProfileFormMapper
{
    public function __construct(private readonly LocationFormMapper $locationMapper)
    {
    }

    /** @return array{lastName: string, firstName: string, middleName: string, licenseNumber: string, licenseIssuedAt: string, snils: string, base: array<string, mixed>, destinations: list<array{location: array<string, mixed>, distance: int, enterprise: ?string}>} */
    public function fromProfile(GetOwnDriverProfileQueryResult $profile): array
    {
        $fullName = $profile->driverDetails?->fullName;

        return [
            'lastName' => $fullName?->lastName->value ?? '',
            'firstName' => $fullName?->firstName->value ?? '',
            'middleName' => $fullName?->middleName->value ?? '',
            'licenseNumber' => $profile->driverDetails?->licenseNumber->formatted() ?? '',
            'licenseIssuedAt' => $profile->driverDetails?->licenseIssuedAt->format('Y-m-d') ?? '',
            'snils' => $profile->driverDetails?->snils->formatted() ?? '',
            'base' => null === $profile->routeSettings?->base ? [
                'id' => null, 'title' => Location::DEFAULT_COUNTRY, 'country' => Location::DEFAULT_COUNTRY,
                'city' => null, 'cityType' => null, 'streetType' => null, 'street' => '', 'house' => '',
                'enterprise' => null, 'latitude' => null, 'longitude' => null,
            ] : $this->locationMapper->present($profile->routeSettings->base),
            'destinations' => array_map(fn (Destination $destination) => [
                'location' => $this->locationMapper->present($destination->location),
                'distance' => $destination->distance,
                'enterprise' => $destination->enterprise,
            ], $profile->routeSettings?->destinations() ?? []),
        ];
    }

    /** @param array<string, mixed> $data */
    public function driverDetails(array $data, GetOwnDriverProfileQueryResult $profile): DriverDetails
    {
        $dateText = (string) ($data['licenseIssuedAt'] ?? '');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateText);
        if (false === $date || $date->format('Y-m-d') !== $dateText) {
            throw new AppException('Укажите корректную дату выдачи удостоверения.');
        }
        if ($profile->driverDetails?->licenseIssuedAt->format('Y-m-d') === $dateText) {
            $date = $profile->driverDetails->licenseIssuedAt;
        }

        return new DriverDetails(
            FullName::of((string) ($data['lastName'] ?? ''), (string) ($data['firstName'] ?? ''), isset($data['middleName']) ? (string) $data['middleName'] : null),
            (string) ($data['licenseNumber'] ?? ''),
            $date,
            (string) ($data['snils'] ?? ''),
        );
    }

    public function coordinatesProvided(mixed $data): bool
    {
        return is_array($data) && (array_key_exists('latitude', $data) || array_key_exists('longitude', $data));
    }
}
