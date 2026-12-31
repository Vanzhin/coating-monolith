<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Waybill;

use App\Shared\Domain\ValueObject\DateTimeInterval;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Tests\Support\WaybillDriverFixture;
use App\Tests\Unit\Waybills\Domain\CatalogLocationFixture;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Route;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\RegistrationNumber;
use App\Waybills\Domain\Aggregate\Vehicle\Vehicle;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Fuel;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Refuelings;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class LocationValidityBoundaryTest extends TestCase
{
    public function test_new_destination_from_restored_snapshot_is_normalized(): void
    {
        $vehicle = $this->vehicle();
        $draft = $this->draft($vehicle);
        $location = Location::fromArray([
            'country' => 'Россия',
            'city' => ['name' => 'Москва', 'type' => SettlementType::City->value],
            'street' => 'Большая   Садовая',
            'house' => '1',
        ]);
        $first = $this->trip($vehicle, null, $location);
        $second = $this->trip($vehicle, $first, $this->location('Другой'));

        $draft->setTrips($first, $second);

        self::assertSame('Большая Садовая', $location->validated()->street);
        self::assertSame('Большая Садовая', $draft->trips()[0]->destination->location->street);
        self::assertSame($draft->trips()[0], $draft->trips()[1]->previous);
    }

    public function test_rejects_untrusted_incomplete_predecessor(): void
    {
        $vehicle = $this->vehicle();
        $draft = $this->draft($vehicle);
        $predecessor = $this->trip($vehicle, null, $this->incomplete());
        $trip = $this->trip($vehicle, $predecessor, $this->location('Другой'));

        $this->expectException(AppException::class);
        $draft->setTrips($trip);
    }

    public function test_rejects_omitted_trip_in_submitted_chain(): void
    {
        $vehicle = $this->vehicle();
        $draft = $this->draft($vehicle);
        $first = $this->trip($vehicle, null, $this->location('Первая'));
        $omitted = $this->trip($vehicle, $first, $this->incomplete());
        $last = $this->trip($vehicle, $omitted, $this->location('Последняя'));

        $this->expectException(AppException::class);
        $draft->setTrips($first, $last);
    }

    public function test_rejects_a_different_trip_with_the_same_id_in_the_chain(): void
    {
        $vehicle = $this->vehicle();
        $draft = $this->draft($vehicle);
        $first = $this->trip($vehicle, null, $this->location('Первая'));
        $middle = $this->trip($vehicle, $first, $this->location('Вторая'));
        $substitute = new RouteLog($middle->id, $vehicle, $first, $middle->date, new Destination($this->incomplete(), 50), RouteLogOrigin::Manual);
        $last = $this->trip($vehicle, $substitute, $this->location('Последняя'));

        $this->expectException(AppException::class);
        $draft->setTrips($first, $middle, $last);
    }

    public function test_rejects_freezing_arbitrary_incomplete_address_or_reference(): void
    {
        foreach ([$this->incomplete(), Location::reference(Uuid::v7())] as $location) {
            $draft = $this->draft($this->vehicle());
            try {
                $draft->freezeDeparture($location);
                self::fail('Нельзя зафиксировать произвольное неполное отправление.');
            } catch (AppException) {
                self::assertNull($draft->approvedDeparture());
            }
        }
    }

    public function test_preserves_unchanged_historical_route_departure(): void
    {
        $vehicle = $this->vehicle();
        $draft = $this->draft($vehicle);
        $predecessor = $this->trip($vehicle, null, $this->incomplete());
        $trip = $this->trip($vehicle, $predecessor, $this->location('Другой'));
        $route = new Route($vehicle, $trip, $trip);
        (new \ReflectionProperty(Waybill::class, 'route'))->setValue($draft, $route);
        (new \ReflectionProperty(Waybill::class, 'routePresent'))->setValue($draft, true);

        $draft->setTrips($trip);
        $draft->freezeDeparture($predecessor->destination->location);
        $draft->revise($draft->period(), 101, new Fuel(30, 25, new Refuelings(), 'АИ-95'), $draft->route());
        $draft->lock();

        self::assertSame($predecessor->destination->location, $draft->approvedDeparture());
        self::assertSame($trip, $draft->trips()[0]);
        self::assertTrue($draft->isLocked());
    }

    public function test_accepts_unchanged_current_historical_location_as_departure(): void
    {
        $vehicle = $this->vehicle();
        $originalDeparture = $vehicle->currentLocation();
        $catalog = CatalogLocationFixture::historical($this->incomplete());
        $historical = $catalog->snapshot();
        (new \ReflectionProperty(Vehicle::class, 'currentLocation'))->setValue($vehicle, $catalog);
        $draft = $this->draft($vehicle);
        $predecessor = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-10'), new Destination($historical, 1), RouteLogOrigin::Manual, $originalDeparture);
        $trip = $this->trip($vehicle, $predecessor, $this->location('Другой'));

        $draft->setTrips($trip);
        $draft->freezeDeparture($historical);

        self::assertSame($historical, $draft->approvedDeparture());
    }

    public function test_accepts_unchanged_historical_root_departure(): void
    {
        $vehicle = $this->vehicle();
        $catalog = CatalogLocationFixture::historical($this->incomplete());
        $historical = $catalog->snapshot();
        (new \ReflectionProperty(Vehicle::class, 'currentLocation'))->setValue($vehicle, $catalog);
        $draft = $this->draft($vehicle);
        $trip = $this->trip($vehicle, null, $this->location('Другой'));

        $draft->setTrips($trip);
        $draft->freezeDeparture($historical);

        self::assertSame($historical, $draft->approvedDeparture());
    }

    public function test_vehicle_rejects_missing_catalog_location_without_mutation(): void
    {
        $vehicle = $this->vehicle();
        $trip = $this->trip($vehicle, null, $this->incomplete());
        $initial = $vehicle->currentLocation();

        try {
            $vehicle->approveRoute(new Route($vehicle, $trip, $trip), null, BigDecimal::of(20));
            self::fail('Отсутствующая точка справочника должна быть отклонена.');
        } catch (AppException $exception) {
            self::assertStringContainsString('не соответствует точке справочника', $exception->getMessage());
            self::assertTrue($initial->hasSameSnapshot($vehicle->currentLocation()));
            self::assertSame(100, $vehicle->currentOdometer());
            self::assertTrue($vehicle->fuelRemaining()->isEqualTo(30));
        }
    }

    public function test_vehicle_preserves_unchanged_historical_current_location(): void
    {
        $vehicle = $this->vehicle();
        $catalog = CatalogLocationFixture::historical($this->incomplete());
        $historical = $catalog->snapshot();
        (new \ReflectionProperty(Vehicle::class, 'currentLocation'))->setValue($vehicle, $catalog);
        $out = $this->trip($vehicle, null, $this->location('Другой'));
        $back = $this->trip($vehicle, $out, $historical);

        $vehicle->approveRoute(new Route($vehicle, $out, $back), null, BigDecimal::of(20), lastLocation: $catalog);

        self::assertTrue($historical->hasSameSnapshot($vehicle->currentLocation()));
        self::assertSame(102, $vehicle->currentOdometer());
    }

    private function vehicle(): Vehicle
    {
        return new Vehicle(Uuid::v7(), 'Модель', new RegistrationNumber('A123BC77'), new \DateTimeImmutable('2025-01-01'), \App\Tests\Unit\Waybills\Domain\CatalogLocationFixture::fromSnapshot($this->location('База')), 100, BigDecimal::of(30));
    }

    private function draft(Vehicle $vehicle): Waybill
    {
        $vehicle->enter(WaybillDriverFixture::withBase(Uuid::v7(), 'owner', new DriverDetails(FullName::of('Водитель', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'), $this->location('База')));

        return Waybill::createDraft(Uuid::v7(), 1, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')));
    }

    private function trip(Vehicle $vehicle, ?RouteLog $previous, Location $destination): RouteLog
    {
        return new RouteLog(Uuid::v7(), $vehicle, $previous, new \DateTimeImmutable('2026-01-10'), new Destination($destination, 1), RouteLogOrigin::Manual);
    }

    private function location(string $city): Location
    {
        return new Location('Россия', new Settlement($city, SettlementType::City), 'Ленина', '1');
    }

    private function incomplete(): Location
    {
        return Location::fromArray(['id' => (string) Uuid::v7(), 'country' => 'Россия', 'city' => 'Старый город', 'street' => '', 'house' => '']);
    }
}
