<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\UseCase\Query\SuggestLocationParties;

use App\Shared\Application\DaData\AddressData;
use App\Shared\Application\DaData\AddressPart;
use App\Shared\Application\DaData\PartyAddress;
use App\Shared\Application\DaData\PartySuggestion;
use App\Waybills\Application\UseCase\Query\SuggestLocationAddresses\AddressSuggestionMapper;
use App\Waybills\Application\UseCase\Query\SuggestLocationParties\PartySuggestionMapper;
use PHPUnit\Framework\TestCase;

final class PartySuggestionMapperTest extends TestCase
{
    public function test_complete_address_and_zero_coordinates(): void
    {
        $data = new AddressData(country: 'Россия', city: new AddressPart('Город', 'г'), settlement: new AddressPart('Посёлок', 'п'), street: new AddressPart('Тестовая', 'ул'), house: new AddressPart('002'), block: new AddressPart('1', 'корп'), latitude: 0.0, longitude: 0.0);
        $item = $this->mapper()->map(new PartySuggestion(' ООО Тест ', address: new PartyAddress(' Адрес ', data: $data)));

        self::assertSame(['source' => 'dadata', 'label' => ' Адрес ', 'country' => 'Россия', 'city' => 'Посёлок', 'cityType' => 'settlement', 'streetType' => 'street', 'street' => 'Тестовая', 'house' => '002, корп. 1', 'latitude' => 0.0, 'longitude' => 0.0, 'enterprise' => ' ООО Тест '], $item);
    }

    public function test_incomplete_address_and_half_coordinate_pair_are_preserved(): void
    {
        $name = str_repeat('Название ', 100);
        $label = str_repeat('Адрес ', 100);
        $data = new AddressData(city: new AddressPart('Город', 'г'), latitude: 12.0);
        $item = $this->mapper()->map(new PartySuggestion($name, address: new PartyAddress($label, data: $data)));

        self::assertSame(['source' => 'dadata', 'label' => $label, 'country' => '', 'city' => 'Город', 'cityType' => 'city', 'streetType' => '', 'street' => '', 'house' => '', 'latitude' => null, 'longitude' => null, 'enterprise' => $name], $item);
    }

    public function test_missing_structured_data_is_not_guessed_from_label(): void
    {
        $item = $this->mapper()->map(new PartySuggestion('Предприятие', address: new PartyAddress('Москва, улица Тестовая, дом 1')));

        self::assertSame(['source' => 'dadata', 'label' => 'Москва, улица Тестовая, дом 1', 'country' => '', 'city' => '', 'cityType' => '', 'streetType' => '', 'street' => '', 'house' => '', 'latitude' => null, 'longitude' => null, 'enterprise' => 'Предприятие'], $item);
    }

    public function test_invalid_coordinate_pair_is_dropped(): void
    {
        foreach ([new AddressData(latitude: 91.0, longitude: 1.0), new AddressData(latitude: 1.0, longitude: INF), new AddressData(longitude: 0.0)] as $data) {
            $item = $this->mapper()->map(new PartySuggestion('Предприятие', address: new PartyAddress('Адрес', data: $data)));
            self::assertNotNull($item);
            self::assertNull($item['latitude']);
            self::assertNull($item['longitude']);
        }
    }

    public function test_missing_or_blank_name_and_address_are_skipped(): void
    {
        $mapper = $this->mapper();
        foreach ([null, '', " \t\n", "\u{00A0}\u{2003}"] as $blank) {
            self::assertNull($mapper->map(new PartySuggestion($blank, address: new PartyAddress('Адрес'))));
            self::assertNull($mapper->map(new PartySuggestion('Предприятие', address: new PartyAddress($blank))));
        }
        self::assertNull($mapper->map(new PartySuggestion('Предприятие')));
        self::assertNotNull($mapper->map(new PartySuggestion('0', address: new PartyAddress('0'))));
    }

    private function mapper(): PartySuggestionMapper
    {
        return new PartySuggestionMapper(new AddressSuggestionMapper());
    }
}
