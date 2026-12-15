<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Route;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\Route\Location;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class LocationTest extends TestCase
{
    public function test_country_defaults_to_russia_but_explicit_values_are_preserved(): void
    {
        self::assertSame('Россия', (new Location())->country);
        self::assertSame('Россия, Москва', (new Location(city: 'Москва'))->toString());
        self::assertSame('Беларусь', (new Location('Беларусь', 'Минск'))->country);
        self::assertSame('', (new Location('', 'Минск'))->country);
    }

    public function test_compares_locations_by_trimmed_name(): void
    {
        $location = new Location(' Склад ');

        self::assertSame('Склад', $location->name);
        self::assertSame('Склад', $location->toString());
        self::assertNull($location->latitude);
        self::assertNull($location->longitude);
        self::assertTrue($location->equals(new Location('Склад')));
        self::assertFalse($location->equals(new Location('Офис')));
    }

    public function test_reference_is_a_link_to_the_catalog_without_address_data(): void
    {
        $id = Uuid::v7();
        $reference = Location::reference($id);

        self::assertTrue($reference->isReference());
        self::assertFalse($reference->hasAddress());
        self::assertSame((string) $id, (string) $reference->id);
        self::assertTrue($reference->hasSameIdentity(new Location(id: $id)));
        self::assertFalse((new Location('Точка', id: $id))->isReference());
    }

    public function test_snapshot_hash_tracks_visible_data_and_identity(): void
    {
        $id = Uuid::v7();
        $first = new Location('Россия', 'Москва', 'Тверская', '1', null, null, null, $id);
        $same = new Location('Россия', 'Москва', 'Тверская', '1', null, null, null, $id);
        $otherHouse = new Location('Россия', 'Москва', 'Тверская', '2', null, null, null, $id);

        self::assertSame($first->snapshotHash(), $same->snapshotHash());
        self::assertNotSame($first->snapshotHash(), $otherHouse->snapshotHash());
    }

    public function test_rejects_blank_name(): void
    {
        $this->expectException(AppException::class);
        new Location(" \t\n");
    }

    public function test_formats_structured_address_for_the_document(): void
    {
        $location = new Location(' Россия ', ' Москва ', ' Тверская ', ' 1А ');
        self::assertSame('Россия, Москва, Тверская, 1А', $location->toString());
        self::assertSame('Россия', $location->country);
        self::assertSame('Москва', $location->city?->name);
        self::assertSame('Тверская', $location->street);
        self::assertSame('1А', $location->house);
        self::assertTrue($location->equals(Location::fromArray($location->jsonSerialize())));
    }

    public function test_compares_address_parts_instead_of_formatted_text(): void
    {
        $first = new Location('Россия, Москва', 'Тверская');
        $second = new Location('Россия', 'Москва', 'Тверская');
        self::assertSame($first->toString(), $second->toString());
        self::assertFalse($first->equals($second));
    }

    public function test_identity_enterprise_and_coordinates_round_trip(): void
    {
        $id = Uuid::v7();
        $location = new Location('Россия', 'Екатеринбург', 'Ирбитская', '8', '  Предприятие  ', 56.8, 60.6, $id);

        $restored = Location::fromArray($location->jsonSerialize());
        self::assertSame((string) $id, (string) $restored->id);
        self::assertSame('Предприятие', $restored->enterprise);
        self::assertSame(56.8, $restored->latitude);
        self::assertSame(60.6, $restored->longitude);
        self::assertSame('Россия, Екатеринбург, Ирбитская, 8, Предприятие', $restored->title());
        self::assertTrue($restored->samePlace(new Location('Россия', 'Екаетринбург', 'Ирбитская', '8', id: $id)));
        self::assertFalse($restored->samePlace(new Location('Россия', 'Екатеринбург', 'Ирбитская', '8', id: Uuid::v7())));
    }

    public function test_old_snapshot_without_identity_uses_exact_address_comparison(): void
    {
        $location = Location::fromArray(['country' => 'Россия', 'city' => 'Екатеринбург', 'street' => '', 'house' => '']);

        self::assertNull($location->id);
        self::assertTrue($location->samePlace(new Location('Россия', 'Екатеринбург')));
        self::assertFalse($location->samePlace(new Location('Россия', 'Екаетринбург')));
    }

    #[DataProvider('snapshots')]
    public function test_compares_the_entire_snapshot(Location $original, Location $other, bool $expected): void
    {
        self::assertSame($expected, $original->hasSameSnapshot($other));
        self::assertSame($expected, $other->hasSameSnapshot($original));
    }

    /** @return iterable<string, array{Location, Location, bool}> */
    public static function snapshots(): iterable
    {
        $snapshot = [
            'id' => '018f0000-0000-7000-8000-000000000001',
            'country' => 'Россия',
            'city' => ['name' => 'Москва', 'type' => 'city'],
            'street' => 'Лесная',
            'house' => '1',
            'enterprise' => 'Склад',
            'latitude' => 55.7,
            'longitude' => 37.6,
        ];
        $legacy = array_replace($snapshot, ['id' => null]);

        yield 'identical snapshot' => [Location::fromArray($snapshot), Location::fromArray($snapshot), true];
        yield 'different id' => [Location::fromArray($snapshot), Location::fromArray(array_replace($snapshot, ['id' => '018f0000-0000-7000-8000-000000000002'])), false];
        yield 'missing id' => [Location::fromArray($snapshot), Location::fromArray($legacy), false];
        yield 'legacy snapshot' => [Location::fromArray($legacy), Location::fromArray($legacy), true];
        yield 'country' => [Location::fromArray($snapshot), Location::fromArray(array_replace($snapshot, ['country' => 'Беларусь'])), false];
        yield 'city name' => [Location::fromArray($snapshot), Location::fromArray(array_replace($snapshot, ['city' => ['name' => 'Минск', 'type' => 'city']])), false];
        yield 'city type' => [Location::fromArray($snapshot), Location::fromArray(array_replace($snapshot, ['city' => ['name' => 'Москва', 'type' => 'village']])), false];
        yield 'missing city' => [Location::fromArray($snapshot), Location::fromArray(array_replace($snapshot, ['city' => null])), false];
        yield 'street' => [Location::fromArray($snapshot), Location::fromArray(array_replace($snapshot, ['street' => 'Новая'])), false];
        yield 'house' => [Location::fromArray($snapshot), Location::fromArray(array_replace($snapshot, ['house' => '2'])), false];
        yield 'enterprise' => [Location::fromArray($snapshot), Location::fromArray(array_replace($snapshot, ['enterprise' => 'Офис'])), false];
        yield 'latitude' => [Location::fromArray($snapshot), Location::fromArray(array_replace($snapshot, ['latitude' => 55.8])), false];
        yield 'longitude' => [Location::fromArray($snapshot), Location::fromArray(array_replace($snapshot, ['longitude' => 37.7])), false];
        yield 'missing coordinates' => [Location::fromArray($snapshot), Location::fromArray(array_replace($snapshot, ['latitude' => null, 'longitude' => null])), false];
        yield 'legacy enterprise' => [Location::fromArray($legacy), Location::fromArray(array_replace($legacy, ['enterprise' => 'Офис'])), false];
        yield 'legacy coordinates' => [Location::fromArray($legacy), Location::fromArray(array_replace($legacy, ['latitude' => 55.8])), false];
    }

    public function test_restores_coordinates_only_for_the_same_unchanged_address(): void
    {
        $id = Uuid::v7();
        $original = new Location('Россия', 'Москва', 'Лесная', '1', 'Склад', 55.7, 37.6, $id);
        $unchanged = new Location('Россия', 'Москва', 'Лесная', '1', 'Другой склад', id: $id);

        $restored = $unchanged->withCoordinatesFromUnchangedAddress($original);

        self::assertSame(55.7, $restored->latitude);
        self::assertSame(37.6, $restored->longitude);
        self::assertSame('Другой склад', $restored->enterprise);
        self::assertNull((new Location('Россия', 'Москва', 'Лесная', '2', id: $id))->withCoordinatesFromUnchangedAddress($original)->latitude);
        self::assertNull((new Location('Россия', 'Москва', 'Лесная', '1', id: Uuid::v7()))->withCoordinatesFromUnchangedAddress($original)->latitude);
        self::assertNull((new Location('Россия', 'Москва', 'Лесная', '1'))->withCoordinatesFromUnchangedAddress($original)->latitude);
    }

    public function test_reconciles_catalog_identity_with_the_actual_address(): void
    {
        $id = Uuid::v7();
        $catalog = new Location('Россия', 'База', latitude: 56.8, longitude: 60.6, id: $id);
        $unchanged = new Location('Россия', 'База', id: $id);
        $changed = new Location('Россия', 'Другой адрес', 'Новая', '2', 'Получатель', 56.8, 60.6, $id);

        $restored = $unchanged->reconcileWithCatalog($catalog);
        $manual = $changed->reconcileWithCatalog($catalog);

        self::assertSame((string) $id, (string) $restored->id);
        self::assertSame(56.8, $restored->latitude);
        self::assertSame(60.6, $restored->longitude);
        self::assertNull($manual->id);
        self::assertNull($manual->latitude);
        self::assertNull($manual->longitude);
        self::assertSame('Другой адрес', $manual->city?->name);
        self::assertSame('Новая', $manual->street);
        self::assertSame('2', $manual->house);
        self::assertSame('Получатель', $manual->enterprise);
        self::assertFalse($manual->samePlace($catalog));
    }

    public function test_preserves_explicit_coordinates_and_supports_old_snapshots_without_ids(): void
    {
        $original = new Location('Россия', 'Москва', latitude: 55.7, longitude: 37.6);
        $unchanged = new Location('Россия', 'Москва');
        $explicit = new Location('Россия', 'Москва', latitude: 55.8, longitude: 37.7);

        self::assertSame(55.7, $unchanged->withCoordinatesFromUnchangedAddress($original)->latitude);
        self::assertSame(55.8, $explicit->withCoordinatesFromUnchangedAddress($original)->latitude);
    }

    public function test_rejects_incomplete_coordinates(): void
    {
        $this->expectException(AppException::class);
        new Location('База', latitude: 56.8);
    }

    #[DataProvider('invalidCoordinates')]
    public function test_rejects_out_of_range_coordinates(float $latitude, float $longitude): void
    {
        $this->expectException(AppException::class);
        new Location('База', latitude: $latitude, longitude: $longitude);
    }

    /** @return iterable<string, array{float, float}> */
    public static function invalidCoordinates(): iterable
    {
        yield 'latitude below minimum' => [-90.1, 60.6];
        yield 'latitude above maximum' => [90.1, 60.6];
        yield 'longitude below minimum' => [56.8, -180.1];
        yield 'longitude above maximum' => [56.8, 180.1];
    }

    public function test_rejects_unicode_whitespace_only(): void
    {
        $this->expectException(AppException::class);
        new Location("\u{00A0}");
    }
}
