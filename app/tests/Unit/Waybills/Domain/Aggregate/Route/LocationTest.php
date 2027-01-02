<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Route;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\UseCase\Command\UpdateLocation\UpdateLocationCommand;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Route\StreetType;
use App\Waybills\Infrastructure\Database\DBAL\LocationType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class LocationTest extends TestCase
{
    public function test_country_city_and_enterprise_allow_255_unicode_characters(): void
    {
        $value = str_repeat('Я', 255);
        $location = new Location($value, new Settlement($value, SettlementType::City), 'Лесная', '1', $value);
        self::assertSame($value, $location->country);
        self::assertSame($value, $location->city->name);
        self::assertSame($value, $location->enterprise);
    }

    #[DataProvider('oversizedAddressFields')]
    public function test_rejects_address_fields_longer_than_255_characters(string $field): void
    {
        $value = str_repeat('Я', 256);
        $this->expectException(AppException::class);
        new Location('country' === $field ? $value : 'Россия', new Settlement('city' === $field ? $value : 'Москва', SettlementType::City), 'Лесная', '1', 'enterprise' === $field ? $value : null);
    }

    /** @return iterable<array{string}> */
    public static function oversizedAddressFields(): iterable
    {
        yield ['country'];
        yield ['city'];
        yield ['enterprise'];
    }

    public function test_with_enterprise_rejects_an_oversized_value(): void
    {
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1');
        $this->expectException(AppException::class);
        $location->withEnterprise(str_repeat('Я', 256));
    }

    public function test_house_accepts_25_unicode_characters_after_trimming(): void
    {
        $house = str_repeat('А', 16).', корп. 1';
        self::assertSame(25, mb_strlen($house));
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', ' '.$house.' ');
        self::assertSame($house, $location->house);
    }

    public function test_house_rejects_more_than_25_unicode_characters(): void
    {
        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Дом точки маршрута не должен превышать 25 символов.');
        new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', str_repeat('А', 26));
    }

    public function test_long_legacy_house_can_be_read_but_not_revalidated(): void
    {
        $data = ['id' => null, 'country' => 'Россия', 'city' => ['name' => 'Москва', 'type' => 'city'], 'street' => 'Лесная', 'house' => str_repeat('А', 26), 'enterprise' => null, 'latitude' => null, 'longitude' => null];
        $location = Location::fromArray($data);
        self::assertSame($data, $location->jsonSerialize());
        self::assertSame($location->snapshotHash(), Location::fromArray($location->jsonSerialize())->snapshotHash());

        $this->expectException(AppException::class);
        $location->validated();
    }

    #[DataProvider('streetTypes')]
    public function test_street_type_is_formatted(StreetType $type, string $expectedLabel): void
    {
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '2, корп. 1', 'Склад', 0.0, 0.0, streetType: $type);

        self::assertSame($type, $location->streetType);
        self::assertSame('Россия, г. Москва, '.$expectedLabel.' Лесная, д. 2, корп. 1', $location->toString());
        self::assertSame($location->jsonSerialize(), Location::fromArray($location->jsonSerialize())->jsonSerialize());
        self::assertSame($type, $location->validated()->withId(Uuid::v7())->withEnterprise('Другое')->streetType);
    }

    /** @return iterable<array{StreetType, string}> */
    public static function streetTypes(): iterable
    {
        yield [StreetType::Street, 'ул.'];
        yield [StreetType::Avenue, 'просп.'];
        yield [StreetType::Lane, 'пер.'];
        yield [StreetType::Passage, 'пр.'];
        yield [StreetType::Square, 'пл.'];
        yield [StreetType::Highway, 'ш.'];
        yield [StreetType::Boulevard, 'б-р'];
        yield [StreetType::Alley, 'ал.'];
        yield [StreetType::Tract, 'тракт'];
    }

    public function test_legacy_address_does_not_invent_missing_types(): void
    {
        $data = ['country' => 'Россия', 'city' => 'Омск', 'street' => 'Мира', 'house' => '1', 'enterprise' => 'Склад'];
        $legacy = Location::fromArray($data);
        self::assertSame('Россия, Омск, Мира, 1', $legacy->toString());
        self::assertSame('Россия, Омск, Мира, 1, Склад', $legacy->title());

        $withStreetType = Location::fromArray($data + ['streetType' => 'avenue']);
        self::assertSame('Россия, Омск, просп. Мира, д. 1', $withStreetType->toString());
        self::assertNull($withStreetType->city?->type);
    }

    public function test_street_type_changes_address_identity_and_does_not_restore_coordinates(): void
    {
        $city = new Settlement('Москва', SettlementType::City);
        $street = new Location('Россия', $city, 'Лесная', '1', 'Склад', 0.0, 0.0, streetType: StreetType::Street);
        $avenue = new Location('Россия', $city, 'Лесная', '1', 'Склад', streetType: StreetType::Avenue);
        $same = new Location('Россия', $city, 'Лесная', '1', 'Склад', 0.0, 0.0, streetType: StreetType::Street);

        self::assertTrue($street->hasSameSnapshot($same));
        self::assertFalse($street->equals($avenue));
        self::assertFalse($street->samePlace($avenue));
        self::assertFalse($street->hasSameDescription($avenue));
        self::assertNull($avenue->withCoordinatesFromUnchangedAddress($street)->latitude);
        self::assertNotSame($street->snapshotHash(), $avenue->snapshotHash());
    }

    public function test_direct_update_preserves_omitted_coordinates_with_named_street_type(): void
    {
        $id = Uuid::v7();
        $city = new Settlement('Москва', SettlementType::City);
        $current = new Location('Россия', $city, 'Лесная', '1', latitude: 55.0, longitude: 37.0, id: $id, streetType: StreetType::Street);
        $address = new Location('Россия', $city, 'Лесная', '1', id: $id, streetType: StreetType::Lane);
        $command = new UpdateLocationCommand($id, $address);

        $result = $command->address->withId($command->id)->validated()->withOmittedFieldsFrom($current, $command->coordinatesProvided);
        self::assertSame(StreetType::Lane, $result->streetType);
        self::assertSame(55.0, $result->latitude);
        self::assertSame(37.0, $result->longitude);
    }

    public function test_direct_update_distinguishes_explicit_clear_and_zero_from_omission(): void
    {
        $city = new Settlement('Москва', SettlementType::City);
        $current = new Location('Россия', $city, 'Лесная', '1', latitude: 55.0, longitude: 37.0, streetType: StreetType::Street);
        $legacy = new Location('Россия', $city, 'Лесная', '1');
        $clear = new Location('Россия', $city, 'Лесная', '1', latitude: null, longitude: null, streetType: StreetType::Lane);
        $zero = new Location('Россия', $city, 'Лесная', '1', latitude: 0.0, longitude: 0.0);

        self::assertSame(55.0, $legacy->withOmittedFieldsFrom($current)->latitude);
        self::assertSame(StreetType::Street, $legacy->withOmittedFieldsFrom($current)->streetType);
        self::assertNull($clear->withOmittedFieldsFrom($current)->latitude);
        self::assertNull($clear->withOmittedFieldsFrom($current)->longitude);
        self::assertSame(0.0, $zero->withOmittedFieldsFrom($current)->latitude);
        self::assertSame(0.0, $zero->withOmittedFieldsFrom($current)->longitude);
    }

    public function test_direct_update_rejects_one_explicit_coordinate_even_when_null(): void
    {
        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Укажите и широту, и долготу.');
        new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: null);
    }

    public function test_unknown_street_type_is_not_restored_as_a_valid_address(): void
    {
        $this->expectException(AppException::class);
        Location::fromArray(['country' => 'Россия', 'city' => ['name' => 'Москва', 'type' => 'city'], 'street' => 'Лесная', 'house' => '1', 'streetType' => 'магистраль']);
    }

    public function test_new_complete_address_is_normalized_and_optional_fields_are_optional(): void
    {
        $location = new Location(' Россия ', new Settlement('Москва', SettlementType::City), "  50  лет\tОктября  ", ' 1 ');
        $location->assertCompleteAddress();
        self::assertSame('50 лет Октября', $location->street);
        self::assertSame('1', $location->house);
        self::assertNull($location->enterprise);
        self::assertNull($location->latitude);
    }

    /** @param array{country?: string, city?: array{name: string, type: ?string}|null, street?: string, house?: string} $fields */
    #[DataProvider('incompleteAddresses')]
    public function test_new_and_restored_addresses_must_pass_the_same_completeness_check(array $fields): void
    {
        $data = array_replace(['country' => 'Россия', 'city' => ['name' => 'Москва', 'type' => 'city'], 'street' => 'Лесная', 'house' => '1'], $fields);
        $restored = Location::fromArray($data);
        try {
            $restored->assertCompleteAddress();
            self::fail('Исторический адрес не должен проходить проверку полноты.');
        } catch (AppException) {
            self::assertSame($data['street'], $restored->street);
        }
        $this->expectException(AppException::class);
        new Location($data['country'], Settlement::fromArray($data['city']), $data['street'], $data['house']);
    }

    /** @return iterable<string, array{array{country?: string, city?: array{name: string, type: ?string}|null, street?: string, house?: string}}> */
    public static function incompleteAddresses(): iterable
    {
        yield 'country' => [['country' => "\u{00A0}"]];
        yield 'city' => [['city' => null]];
        yield 'city type' => [['city' => ['name' => 'Москва', 'type' => null]]];
        yield 'street' => [['street' => ' ']];
        yield 'incorrect street' => [['street' => 'вцкуа34а']];
        yield 'house' => [['house' => "\u{00A0}"]];
    }

    public function test_country_alone_is_not_a_new_address(): void
    {
        $this->expectException(AppException::class);
        new Location('Россия');
    }

    public function test_historical_snapshot_and_copies_preserve_address_without_normalizing(): void
    {
        $id = Uuid::v7();
        $data = ['id' => (string) $id, 'country' => ' Россия ', 'city' => ['name' => ' Москва ', 'type' => null], 'street' => '  вцкуа34а  ', 'house' => ' ', 'enterprise' => ' Склад ', 'latitude' => null, 'longitude' => null];
        $type = new LocationType();
        $platform = new PostgreSQLPlatform();
        $location = $type->convertToPHPValue(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $platform);
        self::assertSame($data, $location->jsonSerialize());
        self::assertSame($data, $location->withId($id)->jsonSerialize());
        self::assertSame(array_replace($data, ['enterprise' => 'Новый']), $location->withEnterprise('Новый')->jsonSerialize());
        $original = Location::fromArray(array_replace($data, ['latitude' => 55.7, 'longitude' => 37.6]));
        self::assertSame($original->jsonSerialize(), $location->withCoordinatesFromUnchangedAddress($original)->jsonSerialize());
        self::assertSame($data, $location->jsonSerialize());
    }

    public function test_reference_and_its_copies_do_not_pass_completeness_check(): void
    {
        $reference = Location::reference(Uuid::v7())->withId(Uuid::v7())->withEnterprise('Склад');
        self::assertTrue($reference->isReference());
        $this->expectException(AppException::class);
        $reference->assertCompleteAddress();
    }

    public function test_valid_restored_address_passes_completeness_check(): void
    {
        $location = Location::fromArray(['country' => 'Россия', 'city' => ['name' => 'Москва', 'type' => 'city'], 'street' => 'Лесная', 'house' => '1']);
        $location->assertCompleteAddress();
        self::assertSame('Лесная', $location->street);
    }

    public function test_validated_returns_normalized_copy_without_changing_restored_snapshot(): void
    {
        $id = Uuid::v7();
        $data = ['id' => (string) $id, 'country' => ' Россия ', 'city' => ['name' => ' Москва ', 'type' => 'city'], 'street' => "  50  лет\tОктября  ", 'house' => ' 1 ', 'enterprise' => ' Склад ', 'latitude' => 55.7, 'longitude' => 37.6];
        $candidate = Location::fromArray($data);

        $validated = $candidate->validated();

        self::assertNotSame($candidate, $validated);
        self::assertSame($data, $candidate->jsonSerialize());
        self::assertSame('Россия', $validated->country);
        self::assertSame('Москва', $validated->city?->name);
        self::assertSame('50 лет Октября', $validated->street);
        self::assertSame('1', $validated->house);
        self::assertSame('Склад', $validated->enterprise);
        self::assertSame(55.7, $validated->latitude);
        self::assertSame(37.6, $validated->longitude);
        self::assertTrue($id->equals($validated->id));
        self::assertFalse($validated->isReference());
    }

    /** @param array{country?: string, city?: array{name: string, type: ?string}|null, street?: string, house?: string} $fields */
    #[DataProvider('incompleteAddresses')]
    public function test_validated_rejects_incomplete_restored_candidates(array $fields): void
    {
        $candidate = Location::fromArray(array_replace(['country' => 'Россия', 'city' => ['name' => 'Москва', 'type' => 'city'], 'street' => 'Лесная', 'house' => '1'], $fields));

        $this->expectException(AppException::class);
        $candidate->validated();
    }

    public function test_validated_rejects_reference(): void
    {
        $this->expectException(AppException::class);
        Location::reference(Uuid::v7())->validated();
    }

    public function test_restores_empty_settlement_name_without_modification(): void
    {
        $data = ['country' => 'Россия', 'city' => ['name' => ' ', 'type' => 'city'], 'street' => 'Лесная', 'house' => '1'];
        $snapshot = Location::fromArray($data);
        self::assertSame($data['city'], $snapshot->jsonSerialize()['city']);

        $this->expectException(AppException::class);
        $snapshot->validated();
    }

    public function test_country_defaults_to_russia_but_explicit_values_are_preserved(): void
    {
        self::assertSame('Россия', self::legacy()->country);
        self::assertSame('Россия, Москва', self::legacy(city: 'Москва')->toString());
        self::assertSame('Беларусь', self::legacy('Беларусь', 'Минск')->country);
        self::assertSame('', self::legacy('', 'Минск')->country);
    }

    public function test_compares_locations_by_trimmed_name(): void
    {
        $location = self::legacy(' Склад ');

        self::assertSame('Склад', $location->name);
        self::assertSame('Склад', $location->toString());
        self::assertNull($location->latitude);
        self::assertNull($location->longitude);
        self::assertTrue($location->equals(self::legacy('Склад')));
        self::assertFalse($location->equals(self::legacy('Офис')));
    }

    public function test_reference_is_a_link_to_the_catalog_without_address_data(): void
    {
        $id = Uuid::v7();
        $reference = Location::reference($id);

        self::assertTrue($reference->isReference());
        self::assertFalse($reference->hasAddress());
        self::assertSame((string) $id, (string) $reference->id);
        self::assertTrue($reference->hasSameIdentity(self::legacy(id: $id)));
        self::assertFalse(self::legacy('Точка', id: $id)->isReference());
    }

    public function test_snapshot_hash_tracks_visible_data_and_identity(): void
    {
        $id = Uuid::v7();
        $first = self::legacy('Россия', 'Москва', 'Тверская', '1', null, null, null, $id);
        $same = self::legacy('Россия', 'Москва', 'Тверская', '1', null, null, null, $id);
        $otherHouse = self::legacy('Россия', 'Москва', 'Тверская', '2', null, null, null, $id);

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
        $location = self::legacy(' Россия ', ' Москва ', ' Тверская ', ' 1А ');
        self::assertSame('Россия, Москва, Тверская, 1А', $location->toString());
        self::assertSame('Россия', $location->country);
        self::assertSame('Москва', $location->city?->name);
        self::assertSame('Тверская', $location->street);
        self::assertSame('1А', $location->house);
        self::assertTrue($location->equals(Location::fromArray($location->jsonSerialize())));
    }

    public function test_compares_address_parts_instead_of_formatted_text(): void
    {
        $first = self::legacy('Россия, Москва', 'Тверская');
        $second = self::legacy('Россия', 'Москва', 'Тверская');
        self::assertSame($first->toString(), $second->toString());
        self::assertFalse($first->equals($second));
    }

    public function test_identity_enterprise_and_coordinates_round_trip(): void
    {
        $id = Uuid::v7();
        $location = self::legacy('Россия', 'Екатеринбург', 'Ирбитская', '8', '  Предприятие  ', 56.8, 60.6, $id);

        $restored = Location::fromArray($location->jsonSerialize());
        self::assertSame((string) $id, (string) $restored->id);
        self::assertSame('Предприятие', $restored->enterprise);
        self::assertSame(56.8, $restored->latitude);
        self::assertSame(60.6, $restored->longitude);
        self::assertSame('Россия, Екатеринбург, Ирбитская, 8, Предприятие', $restored->title());
        self::assertTrue($restored->samePlace(self::legacy('Россия', 'Екаетринбург', 'Ирбитская', '8', id: $id)));
        self::assertFalse($restored->samePlace(self::legacy('Россия', 'Екатеринбург', 'Ирбитская', '8', id: Uuid::v7())));
    }

    public function test_old_snapshot_without_identity_uses_exact_address_comparison(): void
    {
        $location = Location::fromArray(['country' => 'Россия', 'city' => 'Екатеринбург', 'street' => '', 'house' => '']);

        self::assertNull($location->id);
        self::assertTrue($location->samePlace(self::legacy('Россия', 'Екатеринбург')));
        self::assertFalse($location->samePlace(self::legacy('Россия', 'Екаетринбург')));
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
        $original = self::legacy('Россия', 'Москва', 'Лесная', '1', 'Склад', 55.7, 37.6, $id);
        $unchanged = self::legacy('Россия', 'Москва', 'Лесная', '1', 'Другой склад', id: $id);

        $restored = $unchanged->withCoordinatesFromUnchangedAddress($original);

        self::assertSame(55.7, $restored->latitude);
        self::assertSame(37.6, $restored->longitude);
        self::assertSame('Другой склад', $restored->enterprise);
        self::assertNull(self::legacy('Россия', 'Москва', 'Лесная', '2', id: $id)->withCoordinatesFromUnchangedAddress($original)->latitude);
        self::assertNull(self::legacy('Россия', 'Москва', 'Лесная', '1', id: Uuid::v7())->withCoordinatesFromUnchangedAddress($original)->latitude);
        self::assertNull(self::legacy('Россия', 'Москва', 'Лесная', '1')->withCoordinatesFromUnchangedAddress($original)->latitude);
    }

    public function test_reconciles_catalog_identity_with_the_actual_address(): void
    {
        $id = Uuid::v7();
        $catalog = self::legacy('Россия', 'База', latitude: 56.8, longitude: 60.6, id: $id);
        $unchanged = self::legacy('Россия', 'База', id: $id);
        $changed = self::legacy('Россия', 'Другой адрес', 'Новая', '2', 'Получатель', 56.8, 60.6, $id);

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
        $original = self::legacy('Россия', 'Москва', latitude: 55.7, longitude: 37.6);
        $unchanged = self::legacy('Россия', 'Москва');
        $explicit = self::legacy('Россия', 'Москва', latitude: 55.8, longitude: 37.7);

        self::assertSame(55.7, $unchanged->withCoordinatesFromUnchangedAddress($original)->latitude);
        self::assertSame(55.8, $explicit->withCoordinatesFromUnchangedAddress($original)->latitude);
    }

    public function test_rejects_incomplete_coordinates(): void
    {
        $this->expectException(AppException::class);
        self::legacy('База', latitude: 56.8);
    }

    #[DataProvider('invalidCoordinates')]
    public function test_rejects_out_of_range_coordinates(float $latitude, float $longitude): void
    {
        $this->expectException(AppException::class);
        self::legacy('База', latitude: $latitude, longitude: $longitude);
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

    private static function legacy(string $country = Location::DEFAULT_COUNTRY, string $city = '', string $street = '', string $house = '', ?string $enterprise = null, ?float $latitude = null, ?float $longitude = null, ?Uuid $id = null): Location
    {
        return Location::fromArray([
            'country' => trim($country),
            'city' => trim($city),
            'street' => trim($street),
            'house' => trim($house),
            'enterprise' => null === $enterprise || '' === trim($enterprise) ? null : trim($enterprise),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'id' => null === $id ? null : (string) $id,
        ]);
    }
}
