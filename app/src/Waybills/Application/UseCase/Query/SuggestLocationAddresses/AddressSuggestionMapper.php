<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\SuggestLocationAddresses;

use App\Shared\Application\DaData\AddressData;
use App\Shared\Application\DaData\AddressPart;
use App\Shared\Application\DaData\AddressSuggestion;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Route\StreetType;

final class AddressSuggestionMapper
{
    /** @return array<string, string|float|null> */
    public function map(AddressSuggestion $suggestion): array
    {
        return $this->mapAddress($suggestion->value, $suggestion->data);
    }

    /** @return array<string, string|float|null> */
    public function mapAddress(string $label, ?AddressData $data): array
    {
        $data ??= new AddressData();
        $city = $data->settlement ?? $data->city;
        $house = $data->house->name ?? '';
        if ('' !== $house && null !== $data->block && '' !== $data->block->name) {
            $type = $this->type($data->block);
            $house .= ', '.('' !== $type ? rtrim($type, '.').'. ' : '').$data->block->name;
        }
        $hasCoordinates = null !== $data->latitude && null !== $data->longitude
            && is_finite($data->latitude) && is_finite($data->longitude)
            && abs($data->latitude) <= 90 && abs($data->longitude) <= 180;

        return [
            'source' => 'dadata', 'label' => $label,
            'country' => $data->country ?? '', 'city' => $city->name ?? '',
            'cityType' => $this->settlementType($city)->value ?? '',
            'streetType' => StreetType::fromLabel($this->type($data->street))->value ?? '',
            'street' => $data->street->name ?? '', 'house' => $house,
            'latitude' => $hasCoordinates ? $data->latitude : null,
            'longitude' => $hasCoordinates ? $data->longitude : null,
        ];
    }

    private function type(?AddressPart $part): string
    {
        return trim($part->type ?? '') ?: trim($part->typeFull ?? '');
    }

    private function settlementType(?AddressPart $part): ?SettlementType
    {
        $type = mb_strtolower(trim(preg_replace('/[\s\p{Z}]+/u', ' ', $this->type($part)) ?? ''));

        return match (rtrim($type, '.')) {
            'г', 'город' => SettlementType::City,
            'д', 'деревня' => SettlementType::Village,
            'с', 'село' => SettlementType::Selo,
            'п', 'посёлок', 'поселок' => SettlementType::Settlement,
            'х', 'хутор' => SettlementType::Khutor,
            'пгт', 'посёлок городского типа', 'поселок городского типа' => SettlementType::UrbanSettlement,
            default => null,
        };
    }
}
