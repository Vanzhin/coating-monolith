<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\UseCase\Query\SuggestLocationAddresses;

use App\Shared\Application\DaData\AddressData;
use App\Shared\Application\DaData\AddressPart;
use App\Shared\Application\DaData\AddressSuggestion;
use App\Waybills\Application\UseCase\Query\SuggestLocationAddresses\AddressSuggestionMapper;
use PHPUnit\Framework\TestCase;

final class AddressSuggestionMapperTest extends TestCase
{
    public function test_complete_and_partial_addresses(): void
    {
        $mapper = new AddressSuggestionMapper();
        $data = new AddressData(country: 'Россия', city: new AddressPart('Город', 'г'), settlement: new AddressPart('Посёлок', 'п'), street: new AddressPart('Тестовая', 'ул'), house: new AddressPart('002'), block: new AddressPart('1', 'корп'), latitude: 0.0, longitude: 0.0);
        self::assertSame(['source' => 'dadata', 'label' => 'Метка', 'country' => 'Россия', 'city' => 'Посёлок', 'cityType' => 'settlement', 'streetType' => 'street', 'street' => 'Тестовая', 'house' => '002, корп. 1', 'latitude' => 0.0, 'longitude' => 0.0], $mapper->map(new AddressSuggestion('Метка', '', $data)));

        $data = new AddressData(city: new AddressPart('Город', 'неизвестно'), street: new AddressPart('Тестовая', 'тупик'), block: new AddressPart('1'), latitude: 10.0);
        $result = $mapper->map(new AddressSuggestion('', '', $data));
        self::assertSame('', $result['cityType']);
        self::assertSame('', $result['streetType']);
        self::assertSame('', $result['house']);
        self::assertNull($result['latitude']);
        self::assertNull($result['longitude']);
    }

    public function test_known_types_and_fallback(): void
    {
        $mapper = new AddressSuggestionMapper();
        foreach (['Г.' => 'city', 'деревня' => 'village', 'с.' => 'selo', 'поселок' => 'settlement', 'хутор' => 'khutor', 'посёлок   городского типа' => 'urban_settlement'] as $type => $expected) {
            $result = $mapper->map(new AddressSuggestion('', '', new AddressData(city: new AddressPart('Тест', null, $type))));
            self::assertSame($expected, $result['cityType']);
        }
        foreach (['улица' => 'street', 'просп.' => 'avenue', 'пер' => 'lane', 'пр' => 'passage', 'пл' => 'square', 'шоссе' => 'highway', 'б-р' => 'boulevard', 'ал' => 'alley', 'тракт' => 'tract', 'магистраль' => ''] as $type => $expected) {
            $result = $mapper->map(new AddressSuggestion('', '', new AddressData(street: new AddressPart('Тест', $type))));
            self::assertSame($expected, $result['streetType']);
        }
    }
}
