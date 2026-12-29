<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\DaData;

use App\Shared\Application\DaData\AddressData;
use App\Shared\Application\DaData\AddressPart;
use App\Shared\Application\DaData\AddressSuggestionCollection;
use App\Shared\Application\Service\ServiceError;
use App\Shared\Infrastructure\DaData\AddressDataMapper;
use App\Shared\Infrastructure\DaData\AddressSuggestionMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddressSuggestionMapperTest extends TestCase
{
    public function test_full_address_preserves_labels_types_and_string_numbers(): void
    {
        $response = self::fixture('full');
        $suggestion = $this->map($response)->first();
        self::assertNotNull($suggestion);
        self::assertSame($response->suggestions[0]->value, $suggestion->value);
        self::assertSame($response->suggestions[0]->unrestricted_value, $suggestion->unrestrictedValue);
        self::assertEquals(new AddressData(
            country: 'Россия',
            region: new AddressPart('Тестовая', 'обл', 'область'),
            area: new AddressPart('Пробный', 'р-н', 'район'),
            city: new AddressPart('Тестоград', 'г', 'город'),
            settlement: new AddressPart('Макетный', 'п', 'посёлок'),
            street: new AddressPart('Примерная', 'ул', 'улица'),
            house: new AddressPart('2А', 'д', 'дом'),
            block: new AddressPart('002', 'к', 'корпус'),
            flat: new AddressPart('12/3', 'кв', 'квартира'),
            room: new AddressPart('4', 'ком', 'комната'),
            sourceId: '00000000-0000-4000-8000-000000000009',
            sourceLevel: '9',
        ), $suggestion->data);
        self::assertSame('002', $suggestion->data->block?->name);
    }

    public function test_partial_addresses_keep_order_and_do_not_share_missing_parts(): void
    {
        $items = $this->map(self::fixture('partial'), 2);
        self::assertCount(2, $items);
        [$street, $house] = iterator_to_array($items);
        self::assertSame('7', $street->data->sourceLevel);
        self::assertNull($street->data->house);
        self::assertEquals(new AddressPart('Пробный', 'р-н', 'район'), $street->data->cityDistrict);
        self::assertSame(['city_area'], $street->data->unmappedParts->getList());
        self::assertSame('8', $house->data->sourceLevel);
        self::assertSame('2А', $house->data->house?->name);
        self::assertSame([], $house->data->unmappedParts->getList());
    }

    public function test_foreign_city_does_not_need_a_uuid_or_a_street(): void
    {
        $item = $this->map(self::fixture('foreign'))->first();
        self::assertNotNull($item);
        self::assertEquals(new AddressData(
            country: 'Тестландия',
            city: new AddressPart('Макетбург'),
            sourceId: '123456789',
            sourceLevel: '-1',
        ), $item->data);
    }

    public function test_details_use_only_administrative_planning_structure(): void
    {
        $item = $this->map(self::fixture('details'), 1)->first();
        self::assertNotNull($item);
        self::assertEquals(new AddressPart('Первый', 'мкр', 'микрорайон'), $item->data->planningStructure);
        self::assertNull($item->data->subArea);
        self::assertSame([], $item->data->unmappedParts->getList());
    }

    public function test_top_level_sub_area_and_stead_are_kept_but_unrelated_metadata_is_ignored(): void
    {
        $data = $this->mapData('{
            "sub_area":"Пробное", "sub_area_type":"сп", "sub_area_type_full":"сельское поселение",
            "stead":"0", "stead_type":"уч", "stead_type_full":"участок", "fias_level":"75",
            "geo_lat":"0", "geo_lon":"0", "postal_box":" ", "city_area":null, "unknown":{"id":123}
        }');
        self::assertEquals(new AddressData(
            subArea: new AddressPart('Пробное', 'сп', 'сельское поселение'),
            stead: new AddressPart('0', 'уч', 'участок'),
            sourceLevel: '75',
            latitude: 0.0,
            longitude: 0.0,
        ), $data);
        self::assertSame('0', $this->mapData('{"fias_level":"0"}')->sourceLevel);
        self::assertSame('65', $this->mapData('{"fias_level":"65"}')->sourceLevel);
    }

    #[DataProvider('coordinates')]
    public function test_coordinates_are_mapped_independently_without_losing_address(string $json, ?float $latitude, ?float $longitude): void
    {
        $data = $this->mapData($json);
        self::assertSame('Тестоград', $data->city?->name);
        self::assertSame($latitude, $data->latitude);
        self::assertSame($longitude, $data->longitude);
    }

    /** @return iterable<string, array{string, ?float, ?float}> */
    public static function coordinates(): iterable
    {
        yield 'missing' => ['{"city":"Тестоград"}', null, null];
        yield 'null' => ['{"city":"Тестоград","geo_lat":null,"geo_lon":null}', null, null];
        yield 'empty' => ['{"city":"Тестоград","geo_lat":"","geo_lon":" "}', null, null];
        yield 'street without house' => ['{"city":"Тестоград","street":"Примерная","geo_lat":"56.8","geo_lon":"60.6"}', 56.8, 60.6];
        yield 'house and negative coordinates' => ['{"city":"Тестоград","house":"2А","geo_lat":"-56.8","geo_lon":"-60.6"}', -56.8, -60.6];
        yield 'half pair' => ['{"city":"Тестоград","geo_lat":"12.5"}', 12.5, null];
        yield 'zero' => ['{"city":"Тестоград","geo_lat":"0","geo_lon":"0"}', 0.0, 0.0];
        yield 'positive bounds' => ['{"city":"Тестоград","geo_lat":"90","geo_lon":"180"}', 90.0, 180.0];
        yield 'negative bounds' => ['{"city":"Тестоград","geo_lat":"-90","geo_lon":"-180"}', -90.0, -180.0];
        yield 'out of bounds' => ['{"city":"Тестоград","geo_lat":"90.01","geo_lon":"-180.01"}', null, null];
        yield 'invalid strings' => ['{"city":"Тестоград","geo_lat":"abc","geo_lon":"NaN"}', null, null];
        yield 'infinite' => ['{"city":"Тестоград","geo_lat":"1e999","geo_lon":"-1e999"}', null, null];
        yield 'invalid types' => ['{"city":"Тестоград","geo_lat":0,"geo_lon":false}', null, null];
        yield 'invalid objects' => ['{"city":"Тестоград","geo_lat":{},"geo_lon":[]}', null, null];
    }

    public function test_unmapped_parts_contain_only_unique_field_names(): void
    {
        $data = $this->mapData('{
            "postal_box":"0", "city_area":"Макетный",
            "city_district":"\u00a0", "city_district_type":"р-н", "city_district_type_full":"район",
            "divisions":{"administrative":{"planning_structure":{"type_full":"микрорайон"}}},
            "street_type":" ", "house":null, "house_type":"д", "block_type_full":null
        }');
        self::assertNull($data->cityDistrict);
        self::assertNull($data->planningStructure);
        self::assertNull($data->house);
        self::assertSame(['postal_box', 'city_area', 'city_district', 'planning_structure', 'house'], $data->unmappedParts->getList());
    }

    public function test_empty_list_is_distinct_from_one_suggestion_with_empty_data(): void
    {
        self::assertTrue($this->map(self::fixture('empty'))->isEmpty());
        self::assertEquals(new AddressData(), $this->mapData('{}'));
    }

    public function test_invalid_second_item_or_too_many_items_invalidates_the_entire_response(): void
    {
        $mapper = new AddressSuggestionMapper(new AddressDataMapper());
        $error = new ServiceError('Некорректный формат ответа DaData.');
        self::assertEquals($error, $mapper->map(self::fixture('invalid'), 2));
        self::assertEquals($error, $mapper->map(self::fixture('partial'), 1));
    }

    #[DataProvider('invalidResponses')]
    public function test_invalid_response_returns_a_safe_error(string $json): void
    {
        $result = (new AddressSuggestionMapper(new AddressDataMapper()))->map(self::decode($json), 10);
        self::assertEquals(new ServiceError('Некорректный формат ответа DaData.'), $result);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidResponses(): iterable
    {
        yield 'missing list' => ['{}'];
        yield 'null list' => ['{"suggestions":null}'];
        yield 'object instead of list' => ['{"suggestions":{}}'];
        yield 'null item' => ['{"suggestions":[null]}'];
        yield 'missing labels' => ['{"suggestions":[{"data":{}}]}'];
        yield 'null value' => ['{"suggestions":[{"value":null,"unrestricted_value":"test","data":{}}]}'];
        yield 'blank label' => ['{"suggestions":[{"value":" ","unrestricted_value":"test","data":{}}]}'];
        yield 'null unrestricted value' => ['{"suggestions":[{"value":"test","unrestricted_value":null,"data":{}}]}'];
        yield 'numeric label' => ['{"suggestions":[{"value":123,"unrestricted_value":"test","data":{}}]}'];
        foreach ([
            'null', '[]', '{"house":2}', '{"street_type":false}', '{"area_type_full":{}}',
            '{"fias_id":123}', '{"fias_level":0}', '{"country":[]}', '{"city_area":true}',
            '{"divisions":[]}', '{"divisions":{"administrative":false}}',
            '{"divisions":{"administrative":{"planning_structure":"invalid"}}}',
        ] as $data) {
            yield 'invalid data: '.$data => ['{"suggestions":[{"value":"test","unrestricted_value":"test","data":'.$data.'}]}'];
        }
    }

    private function mapData(string $data): AddressData
    {
        $response = self::decode('{"suggestions":[{"value":"test","unrestricted_value":"test","data":'.$data.'}]}');
        $item = $this->map($response)->first();
        self::assertNotNull($item);

        return $item->data;
    }

    private function map(\stdClass $response, int $count = 10): AddressSuggestionCollection
    {
        $result = (new AddressSuggestionMapper(new AddressDataMapper()))->map($response, $count);
        self::assertInstanceOf(AddressSuggestionCollection::class, $result);

        return $result;
    }

    private static function fixture(string $name): \stdClass
    {
        $json = file_get_contents(__DIR__.'/Fixtures/'.$name.'.json');
        self::assertNotFalse($json);

        return self::decode($json);
    }

    private static function decode(string $json): \stdClass
    {
        return json_decode($json, flags: JSON_THROW_ON_ERROR);
    }
}
