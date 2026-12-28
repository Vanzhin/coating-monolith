<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\Service;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\DTO\CreateWaybillInput;
use App\Waybills\Application\DTO\WaybillFuelInput;
use App\Waybills\Application\DTO\WaybillLocationInput;
use App\Waybills\Application\DTO\WaybillPeriodInput;
use App\Waybills\Application\DTO\WaybillRefuelingInput;
use App\Waybills\Application\DTO\WaybillTripInput;
use App\Waybills\Application\Service\WaybillCreationValuesBuilder;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Vehicle\FuelType;
use PHPUnit\Framework\TestCase;

final class WaybillCreationValuesBuilderTest extends TestCase
{
    private const ID = '018f0741-20a1-7f11-a111-111111111111';

    public function test_builds_values_and_automatic_original(): void
    {
        $date = new \DateTimeImmutable('2026-01-02 12:30:00+03:00');
        $end = new \DateTimeImmutable('2026-01-03 23:59:59.999999+03:00');
        $period = new WaybillPeriodInput($date, $end);
        $location = $this->location();
        $trip = new WaybillTripInput(self::ID, $date, $location, 15, 'automatic', self::ID, $date, $location, 12);
        $input = new CreateWaybillInput($period, 123, new WaybillFuelInput('9.5', 'ДТ'), true, [new WaybillRefuelingInput(null, $date, 'ДТ', '2.500')], [$period], null, [$trip]);

        $result = (new WaybillCreationValuesBuilder())->build($input, '10.25');
        self::assertSame($end, $result->period->to());
        self::assertSame($end, $result->absences[0]->to());
        self::assertSame('ДТ', $result->fuel->type());
        self::assertSame(9.5, $result->fuel->remaining());
        self::assertSame('2.500', (string) $result->refuelings->items[0]->quantity);
        self::assertSame(FuelType::Diesel, $result->refuelings->items[0]->fuelType);
        self::assertSame($date, $result->refuelings->items[0]->date);
        self::assertSame(RouteLogOrigin::Automatic, $result->trips[0]->origin);
        self::assertSame(12, $result->trips[0]->originalDestination->distance);
        self::assertSame(0.0, $result->trips[0]->destination->location->latitude);
        self::assertSame(0.0, $result->trips[0]->destination->location->longitude);
    }

    public function test_legacy_and_explicit_street_type_are_distinguished(): void
    {
        $legacy = 'Россия|Москва|city|Лесная|1|';
        self::assertTrue($this->buildLocation($this->location(linked: true, seen: $legacy))->isReference());
        self::assertFalse($this->buildLocation($this->location(linked: true, seen: $legacy, streetTypeProvided: true))->isReference());
        self::assertTrue($this->buildLocation($this->location(linked: true, seen: 'Россия|Москва|city||Лесная|1|', streetTypeProvided: true))->isReference());
        self::assertFalse($this->buildLocation($this->location(linked: true, seen: 'Россия|Москва|city||Другая|1|', streetTypeProvided: true))->isReference());
    }

    public function test_omitted_and_explicit_empty_coordinates_are_distinct(): void
    {
        $omitted = $this->buildLocation($this->location(coordinates: null));
        $empty = $this->buildLocation($this->location(coordinates: ''));
        $current = Location::fromInputArray(['country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Лесная', 'house' => '1', 'latitude' => 0.0, 'longitude' => 0.0]);
        self::assertSame(0.0, $omitted->withOmittedFieldsFrom($current)->latitude);
        self::assertNull($empty->withOmittedFieldsFrom($current)->latitude);
    }

    public function test_invalid_origin_is_rejected(): void
    {
        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Некорректное происхождение поездки.');
        $this->buildLocation($this->location(), 'bad');
    }

    public function test_invalid_location_id_is_rejected_even_when_linked(): void
    {
        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Некорректный идентификатор точки маршрута.');
        $this->buildLocation($this->location(linked: true, id: 'bad'));
    }

    public function test_invalid_street_type_is_rejected(): void
    {
        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Некорректный тип улицы точки маршрута.');
        $this->buildLocation($this->location(streetTypeProvided: true, streetType: 'bad'));
    }

    public function test_invalid_refueling_type_is_rejected(): void
    {
        $date = new \DateTimeImmutable('2026-01-02');
        $period = new WaybillPeriodInput($date, $date);
        $input = new CreateWaybillInput($period, null, null, true, [new WaybillRefuelingInput(null, $date, 'bad', '1')], [], null, []);
        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Укажите вид топлива заправки.');
        (new WaybillCreationValuesBuilder())->build($input, '1');
    }

    public function test_invalid_refueling_quantity_is_rejected(): void
    {
        $date = new \DateTimeImmutable('2026-01-02');
        $period = new WaybillPeriodInput($date, $date);
        $input = new CreateWaybillInput($period, null, null, true, [new WaybillRefuelingInput(null, $date, 'ДТ', 'bad')], [], null, []);
        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Укажите корректное количество топлива.');
        (new WaybillCreationValuesBuilder())->build($input, '1');
    }

    public function test_reference_without_seen_address_does_not_parse_unused_fields(): void
    {
        $location = $this->location(linked: true, streetTypeProvided: true, streetType: 'bad', coordinates: 'bad');
        self::assertTrue($this->buildLocation($location)->isReference());
    }

    public function test_invalid_settlement_type_is_rejected(): void
    {
        $location = new WaybillLocationInput(null, false, '', 'Россия', 'Москва', 'bad', null, 'Лесная', '1', null, null, null, ['country', 'city', 'cityType', 'street', 'house']);
        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Некорректный тип населённого пункта.');
        $this->buildLocation($location);
    }

    private function buildLocation(WaybillLocationInput $location, string $origin = ''): Location
    {
        $date = new \DateTimeImmutable('2026-01-02');
        $period = new WaybillPeriodInput($date, $date);
        $trip = new WaybillTripInput(null, $date, $location, 1, $origin, null, null, null, null);
        $input = new CreateWaybillInput($period, null, null, true, null, [], null, [$trip]);

        return (new WaybillCreationValuesBuilder())->build($input, '1')->trips[0]->destination->location;
    }

    private function location(bool $linked = false, string $seen = '', bool $streetTypeProvided = false, ?string $streetType = null, ?string $coordinates = '0', ?string $id = self::ID): WaybillLocationInput
    {
        $fields = ['country', 'city', 'cityType', 'street', 'house', 'enterprise'];
        if ($streetTypeProvided) {
            $fields[] = 'streetType';
        }
        if (null !== $coordinates) {
            $fields[] = 'latitude';
            $fields[] = 'longitude';
        }

        return new WaybillLocationInput($id, $linked, $seen, 'Россия', 'Москва', 'city', $streetType, 'Лесная', '1', '', $coordinates, $coordinates, $fields);
    }
}
