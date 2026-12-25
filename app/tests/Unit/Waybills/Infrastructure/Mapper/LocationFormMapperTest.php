<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Mapper;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class LocationFormMapperTest extends TestCase
{
    public function test_search_presentation_separates_address_and_details_without_repeating_enterprise(): void
    {
        $mapper = new LocationFormMapper();
        $city = new Settlement('Москва', SettlementType::City);
        $withEnterprise = $mapper->present(new Location('Россия', $city, 'Лесная', '1', 'Склад'));
        self::assertSame('Лесная, 1', $withEnterprise['searchAddress']);
        self::assertSame('г. Москва, Россия, Склад', $withEnterprise['searchDetails']);
        self::assertSame('Россия, г. Москва, Лесная, 1, Склад', $withEnterprise['title']);

        $withoutEnterprise = $mapper->present(new Location('Россия', $city, 'Лесная', '1'));
        self::assertSame('Лесная, 1', $withoutEnterprise['searchAddress']);
        self::assertSame('г. Москва, Россия', $withoutEnterprise['searchDetails']);
        self::assertSame('Россия, г. Москва, Лесная, 1', $withoutEnterprise['title']);

        $historical = $mapper->present(Location::fromArray([
            'country' => 'Россия', 'city' => 'Москва', 'street' => '', 'house' => '', 'enterprise' => 'Склад',
        ]));
        self::assertSame('Россия, Москва', $historical['searchAddress']);
        self::assertSame('Склад', $historical['searchDetails']);
        self::assertSame('Россия, Москва, Склад', $historical['title']);
    }

    public function test_legacy_incomplete_address_round_trips_without_validation(): void
    {
        $mapper = new LocationFormMapper();
        $id = (string) Uuid::v7();
        $address = $mapper->fromArray(['id' => $id, 'city' => 'Москва', 'street' => 'вцкуа34а']);

        self::assertSame($id, (string) $address->id);
        self::assertSame('вцкуа34а', $mapper->present($address)['street']);
        self::assertSame($address->jsonSerialize(), $mapper->fromArray($mapper->present($address))->jsonSerialize());
    }

    public function test_form_fields_and_coordinates_are_mapped(): void
    {
        $address = (new LocationFormMapper())->fromArray([
            'country' => ' Россия ', 'city' => 'Москва', 'cityType' => 'city',
            'street' => ' Лесная ', 'house' => ' 1 ', 'latitude' => '55.5', 'longitude' => '37.5',
        ], ' Склад ');

        self::assertSame('city', $address->city?->type?->value);
        self::assertSame(' Лесная ', $address->street);
        self::assertSame(' Склад ', $address->enterprise);
        self::assertSame(55.5, $address->latitude);
        $validated = $address->validated();
        self::assertSame('Россия', $validated->country);
        self::assertSame('Лесная', $validated->street);
        self::assertSame('1', $validated->house);
        self::assertSame('Склад', $validated->enterprise);
    }

    public function test_historical_address_with_spaces_round_trips_unchanged(): void
    {
        $mapper = new LocationFormMapper();
        $original = Location::fromArray([
            'id' => (string) Uuid::v7(),
            'country' => ' Россия ',
            'city' => ['name' => ' Москва ', 'type' => 'city'],
            'street' => ' Лесная ',
            'house' => ' 1 ',
            'enterprise' => ' Склад ',
            'latitude' => 55.5,
            'longitude' => 37.5,
        ]);

        $restored = $mapper->fromArray($mapper->present($original));

        self::assertSame($original->jsonSerialize(), $restored->jsonSerialize());
        self::assertSame($original->snapshotHash(), $restored->snapshotHash());
    }

    public function test_invalid_coordinate_shape_is_rejected(): void
    {
        $this->expectException(AppException::class);
        (new LocationFormMapper())->fromArray(['latitude' => 'NaN']);
    }

    public function test_structured_address_and_zero_coordinates_round_trip(): void
    {
        $mapper = new LocationFormMapper();
        $location = $mapper->fromArray(['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'streetType' => 'lane', 'street' => 'Лесной', 'house' => '2', 'enterprise' => 'Склад', 'latitude' => '0', 'longitude' => '0']);
        $presented = $mapper->present($location);

        self::assertSame('lane', $presented['streetType']);
        self::assertSame('пер. Лесной, д. 2', $presented['searchAddress']);
        self::assertSame(0.0, $presented['latitude']);
        self::assertSame(0.0, $presented['longitude']);
        self::assertSame($location->jsonSerialize(), $mapper->fromArray($presented)->jsonSerialize());
    }

    public function test_unknown_street_type_is_rejected(): void
    {
        $this->expectException(AppException::class);
        (new LocationFormMapper())->fromArray(['streetType' => 'unknown']);
    }

    public function test_missing_fields_are_distinct_from_explicit_clearing(): void
    {
        $mapper = new LocationFormMapper();
        $current = $mapper->fromArray(['streetType' => 'lane', 'latitude' => '55', 'longitude' => '37']);
        $missing = $mapper->fromArray([])->withOmittedFieldsFrom($current);
        $cleared = $mapper->fromArray(['streetType' => '', 'latitude' => '', 'longitude' => ''])->withOmittedFieldsFrom($current);

        self::assertSame('lane', $missing->streetType?->value);
        self::assertSame(55.0, $missing->latitude);
        self::assertSame(37.0, $missing->longitude);
        self::assertNull($cleared->streetType);
        self::assertNull($cleared->latitude);
        self::assertNull($cleared->longitude);
    }

    public function test_one_coordinate_field_even_if_empty_is_rejected(): void
    {
        $this->expectException(AppException::class);
        (new LocationFormMapper())->fromArray(['latitude' => '']);
    }

    public function test_missing_address_fields_are_restored_independently(): void
    {
        $mapper = new LocationFormMapper();
        $current = $mapper->fromArray(['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Лесная', 'house' => '1', 'enterprise' => 'Склад']);

        $changedHouse = $mapper->fromArray(['house' => '2'])->withId(Uuid::v7())->withOmittedFieldsFrom($current);
        self::assertSame('Россия', $changedHouse->country);
        self::assertSame('Москва', $changedHouse->city?->name);
        self::assertSame('city', $changedHouse->city->type?->value);
        self::assertSame('Лесная', $changedHouse->street);
        self::assertSame('2', $changedHouse->house);
        self::assertSame('Склад', $changedHouse->enterprise);

        $changedCity = $mapper->fromArray(['city' => 'Казань'])->withOmittedFieldsFrom($current);
        self::assertSame('Казань', $changedCity->city?->name);
        self::assertSame('city', $changedCity->city->type?->value);
        $changedType = $mapper->fromArray(['cityType' => 'village'])->withOmittedFieldsFrom($current);
        self::assertSame('Москва', $changedType->city?->name);
        self::assertSame('village', $changedType->city->type?->value);
    }

    public function test_explicit_empty_fields_are_not_restored(): void
    {
        $mapper = new LocationFormMapper();
        $current = $mapper->fromArray(['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Лесная', 'house' => '1', 'enterprise' => 'Склад']);
        $address = $mapper->fromArray(['country' => '', 'city' => '', 'street' => '', 'house' => '', 'enterprise' => ''])->withOmittedFieldsFrom($current);
        self::assertSame('', $address->country);
        self::assertNull($address->city);
        self::assertSame('', $address->street);
        self::assertSame('', $address->house);
        self::assertNull($address->enterprise);
        self::assertNull($mapper->fromArray(['cityType' => ''])->withOmittedFieldsFrom($current)->city?->type);
        $this->expectException(AppException::class);
        $address->validated();
    }
}
