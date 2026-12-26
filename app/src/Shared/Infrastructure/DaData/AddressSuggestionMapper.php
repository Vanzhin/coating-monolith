<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\DaData;

use App\Shared\Application\DaData\AddressData;
use App\Shared\Application\DaData\AddressPart;
use App\Shared\Application\DaData\AddressSuggestion;
use App\Shared\Application\DaData\AddressSuggestionCollection;
use App\Shared\Application\Service\ServiceError;
use App\Shared\Domain\Aggregate\Collection\StringCollection;

final readonly class AddressSuggestionMapper
{
    public function map(#[\SensitiveParameter] \stdClass $response, int $count): AddressSuggestionCollection|ServiceError
    {
        try {
            $suggestions = $response->suggestions ?? null;
            if (!\is_array($suggestions) || !array_is_list($suggestions) || \count($suggestions) > $count) {
                throw new \UnexpectedValueException();
            }

            $items = [];
            foreach ($suggestions as $suggestion) {
                if (!$suggestion instanceof \stdClass) {
                    throw new \UnexpectedValueException();
                }
                $data = $this->optionalObject($suggestion->data ?? null) ?? throw new \UnexpectedValueException();
                $items[] = new AddressSuggestion(
                    value: $this->text($suggestion->value ?? null) ?? throw new \UnexpectedValueException(),
                    unrestrictedValue: $this->text($suggestion->unrestricted_value ?? null) ?? throw new \UnexpectedValueException(),
                    data: $this->address($data),
                );
            }
        } catch (\UnexpectedValueException) {
            return new ServiceError('Некорректный формат ответа DaData.');
        }

        return new AddressSuggestionCollection(...$items);
    }

    private function address(#[\SensitiveParameter] \stdClass $data): AddressData
    {
        $unmapped = [];
        foreach (['postal_box', 'city_area'] as $field) {
            if (null !== $this->text($data->{$field} ?? null)) {
                $unmapped[] = $field;
            }
        }

        return new AddressData(
            country: $this->text($data->country ?? null),
            region: $this->part($data, 'region', $unmapped),
            area: $this->part($data, 'area', $unmapped),
            subArea: $this->part($data, 'sub_area', $unmapped),
            city: $this->part($data, 'city', $unmapped),
            cityDistrict: $this->part($data, 'city_district', $unmapped),
            settlement: $this->part($data, 'settlement', $unmapped),
            planningStructure: $this->part($data, 'planning_structure', $unmapped),
            street: $this->part($data, 'street', $unmapped),
            stead: $this->part($data, 'stead', $unmapped),
            house: $this->part($data, 'house', $unmapped),
            block: $this->part($data, 'block', $unmapped),
            flat: $this->part($data, 'flat', $unmapped),
            room: $this->part($data, 'room', $unmapped),
            sourceId: $this->text($data->fias_id ?? null),
            sourceLevel: $this->text($data->fias_level ?? null),
            unmappedParts: new StringCollection(...$unmapped),
            latitude: $this->coordinate($data->geo_lat ?? null, 90),
            longitude: $this->coordinate($data->geo_lon ?? null, 180),
        );
    }

    private function coordinate(#[\SensitiveParameter] mixed $value, int $limit): ?float
    {
        if (!\is_string($value) || !is_numeric($value)) {
            return null;
        }

        $coordinate = (float) $value;

        return is_finite($coordinate) && abs($coordinate) <= $limit ? $coordinate : null;
    }

    /** @param list<string> $unmapped */
    private function part(#[\SensitiveParameter] \stdClass $data, string $field, array &$unmapped): ?AddressPart
    {
        if ('planning_structure' === $field) {
            $divisions = $this->optionalObject($data->divisions ?? null);
            $administrative = $this->optionalObject($divisions->administrative ?? null);
            $part = $this->optionalObject($administrative->planning_structure ?? null);
            $name = $this->text($part->name ?? null);
            $type = $this->text($part->type ?? null);
            $typeFull = $this->text($part->type_full ?? null);
        } else {
            $name = $this->text($data->{$field} ?? null);
            $type = $this->text($data->{$field.'_type'} ?? null);
            $typeFull = $this->text($data->{$field.'_type_full'} ?? null);
        }

        if (null !== $name) {
            return new AddressPart($name, $type, $typeFull);
        }
        if (null !== $type || null !== $typeFull) {
            $unmapped[] = $field;
        }

        return null;
    }

    private function optionalObject(#[\SensitiveParameter] mixed $value): ?\stdClass
    {
        if (null !== $value && !$value instanceof \stdClass) {
            throw new \UnexpectedValueException();
        }

        return $value;
    }

    private function text(#[\SensitiveParameter] mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }
        if (!\is_string($value)) {
            throw new \UnexpectedValueException();
        }

        return '' === mb_trim($value) ? null : $value;
    }
}
