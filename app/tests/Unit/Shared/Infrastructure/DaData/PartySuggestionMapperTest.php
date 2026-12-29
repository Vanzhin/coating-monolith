<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\DaData;

use App\Shared\Application\DaData\PartySuggestion;
use App\Shared\Application\DaData\PartySuggestionCollection;
use App\Shared\Application\Service\ServiceError;
use App\Shared\Infrastructure\DaData\AddressDataMapper;
use App\Shared\Infrastructure\DaData\PartySuggestionMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PartySuggestionMapperTest extends TestCase
{
    public function test_enterprises_keep_names_and_nested_address_details_in_order(): void
    {
        $items = $this->map('{"suggestions":[
            {"value":"ООО Пример","unrestricted_value":"ООО Пример полное","data":{"type":"LEGAL","address":{"value":"Тестоград, ул Примерная, д 2","unrestricted_value":"Россия, Тестоград, ул Примерная, д 2","data":{"country":"Россия","city":"Тестоград","city_type":"г","street":"Примерная","house":"2","block":"002","geo_lat":"56.8","geo_lon":"60.6"}}}},
            {"value":"ИП Примеров","data":{"type":"INDIVIDUAL","address":{"value":"Тестоград","data":{"city":"Тестоград"}}}},
            {"value":"Филиал","data":{"branch_type":"BRANCH","address":{"value":"Другой город"}}}
        ]}');

        self::assertSame(3, $items->count());
        [$legal, $individual, $branch] = iterator_to_array($items);
        self::assertInstanceOf(PartySuggestion::class, $legal);
        self::assertInstanceOf(PartySuggestion::class, $individual);
        self::assertInstanceOf(PartySuggestion::class, $branch);
        self::assertNotNull($legal->address);
        self::assertNotNull($legal->address->data);
        self::assertNotNull($individual->address);
        self::assertNotNull($individual->address->data);
        self::assertNotNull($branch->address);
        self::assertSame('ООО Пример', $legal->value);
        self::assertSame('ООО Пример полное', $legal->unrestrictedValue);
        self::assertSame('Тестоград, ул Примерная, д 2', $legal->address->value);
        self::assertSame('Россия, Тестоград, ул Примерная, д 2', $legal->address->unrestrictedValue);
        self::assertSame('Россия', $legal->address->data->country);
        self::assertSame('Тестоград', $legal->address->data->city?->name);
        self::assertSame('г', $legal->address->data->city->type);
        self::assertSame('Примерная', $legal->address->data->street?->name);
        self::assertSame('2', $legal->address->data->house?->name);
        self::assertSame('002', $legal->address->data->block?->name);
        self::assertSame(56.8, $legal->address->data->latitude);
        self::assertSame(60.6, $legal->address->data->longitude);
        self::assertSame('ИП Примеров', $individual->value);
        self::assertSame('Тестоград', $individual->address->data->city?->name);
        self::assertNull($individual->address->data->house);
        self::assertSame('Филиал', $branch->value);
        self::assertSame('Другой город', $branch->address->value);
        self::assertNull($branch->address->data);
    }

    public function test_missing_null_and_empty_names_and_addresses_are_not_discarded(): void
    {
        $items = $this->map('{"suggestions":[
            {},
            {"value":null,"unrestricted_value":null,"data":{"address":null}},
            {"value":"","unrestricted_value":" ","data":{"address":{"value":"","unrestricted_value":" ","data":null}}},
            {"data":{"address":{"data":{"city":"Тестоград"}}}}
        ]}');

        self::assertSame(4, $items->count());
        [$missing, $nulls, $empty, $partial] = iterator_to_array($items);
        self::assertNull($missing->value);
        self::assertNull($missing->address);
        self::assertNull($nulls->value);
        self::assertNull($nulls->address);
        self::assertSame('', $empty->value);
        self::assertSame(' ', $empty->unrestrictedValue);
        self::assertNotNull($empty->address);
        self::assertSame('', $empty->address->value);
        self::assertSame(' ', $empty->address->unrestrictedValue);
        self::assertNull($empty->address->data);
        self::assertNotNull($partial->address);
        self::assertNull($partial->address->value);
        self::assertSame('Тестоград', $partial->address->data?->city?->name);
    }

    #[DataProvider('coordinates')]
    public function test_address_coordinates_are_mapped_independently(string $latitude, string $longitude, ?float $expectedLatitude, ?float $expectedLongitude): void
    {
        $json = '{"suggestions":[{"data":{"address":{"data":{"geo_lat":'.$latitude.',"geo_lon":'.$longitude.'}}}}]}';
        $data = $this->map($json)->first()?->address?->data;
        self::assertNotNull($data);
        self::assertSame($expectedLatitude, $data->latitude);
        self::assertSame($expectedLongitude, $data->longitude);
    }

    /** @return iterable<string, array{string, string, ?float, ?float}> */
    public static function coordinates(): iterable
    {
        yield 'normal' => ['"56.8"', '"60.6"', 56.8, 60.6];
        yield 'zero' => ['"0"', '"0"', 0.0, 0.0];
        yield 'null' => ['null', 'null', null, null];
        yield 'half pair' => ['"12.5"', 'null', 12.5, null];
        yield 'out of range' => ['"90.01"', '"-180.01"', null, null];
        yield 'invalid coordinate types' => ['0', 'false', null, null];
    }

    public function test_empty_list_and_count_limit(): void
    {
        self::assertTrue($this->map('{"suggestions":[]}')->isEmpty());
        self::assertEquals(new ServiceError('Некорректный формат ответа DaData.'), $this->mapper()->map(self::decode('{"suggestions":[{},{}]}'), 1));
    }

    #[DataProvider('invalidResponses')]
    public function test_invalid_envelope_or_field_type_returns_safe_error(string $json): void
    {
        self::assertEquals(new ServiceError('Некорректный формат ответа DaData.'), $this->mapper()->map(self::decode($json), 10));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidResponses(): iterable
    {
        yield 'missing list' => ['{}'];
        yield 'null list' => ['{"suggestions":null}'];
        yield 'object list' => ['{"suggestions":{}}'];
        yield 'non-object item' => ['{"suggestions":[null]}'];
        yield 'invalid second item' => ['{"suggestions":[{},false]}'];
        yield 'numeric name' => ['{"suggestions":[{"value":123}]}'];
        yield 'invalid unrestricted name' => ['{"suggestions":[{"unrestricted_value":[]}]}'];
        yield 'invalid party data' => ['{"suggestions":[{"data":[]}]}'];
        yield 'invalid address' => ['{"suggestions":[{"data":{"address":"address"}}]}'];
        yield 'invalid address value' => ['{"suggestions":[{"data":{"address":{"value":false}}}]}'];
        yield 'invalid address unrestricted value' => ['{"suggestions":[{"data":{"address":{"unrestricted_value":{}}}}]}'];
        yield 'invalid address data' => ['{"suggestions":[{"data":{"address":{"data":[]}}}]}'];
        yield 'invalid structured address field' => ['{"suggestions":[{"data":{"address":{"data":{"house":2}}}}]}'];
    }

    private function map(string $json): PartySuggestionCollection
    {
        $result = $this->mapper()->map(self::decode($json), 10);
        self::assertInstanceOf(PartySuggestionCollection::class, $result);

        return $result;
    }

    private function mapper(): PartySuggestionMapper
    {
        return new PartySuggestionMapper(new AddressDataMapper());
    }

    private static function decode(string $json): \stdClass
    {
        return json_decode($json, flags: JSON_THROW_ON_ERROR);
    }
}
