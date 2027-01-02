<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Route;

use App\Shared\Infrastructure\Exception\AppException;
use App\Tests\Unit\Waybills\Domain\CatalogLocationFixture;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Route;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\RegistrationNumber;
use App\Waybills\Domain\Aggregate\Vehicle\Vehicle;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class RouteLogTest extends TestCase
{
    public function test_stores_trip_data(): void
    {
        $date = new \DateTimeImmutable('2026-01-01');
        $vehicle = $this->vehicle();
        $destination = new Destination($this->location('Б'), 1, '  Склад  ');
        $settings = new RouteSettings($vehicle->currentLocation(), $destination);
        $log = new RouteLog(Uuid::v7(), $vehicle, null, $date, $settings->destinations()[0], RouteLogOrigin::Manual);
        $next = new RouteLog(Uuid::v7(), $vehicle, $log, $date, new Destination($this->location('В'), 2), RouteLogOrigin::Manual);

        self::assertSame($date, $log->date);
        self::assertTrue($vehicle->currentLocation()->hasSameSnapshot($log->departure()));
        self::assertSame($destination, $log->destination);
        self::assertSame('Склад', $log->destination->enterprise);
        self::assertSame(1, $log->distanceInKilometers());
        self::assertSame($destination->location, $next->departure());
        self::assertSame(RouteLogOrigin::Manual, $log->origin);
        $idProperty = new \ReflectionProperty(RouteLog::class, 'id');
        self::assertTrue($idProperty->isPublic());
        self::assertTrue($idProperty->isPrivateSet());
        self::assertFalse($idProperty->isReadOnly());
        foreach (['vehicle', 'previous', 'date', 'destination', 'origin'] as $property) {
            self::assertTrue((new \ReflectionProperty(RouteLog::class, $property))->isReadOnly());
        }
    }

    public function test_id_cannot_be_changed_from_outside(): void
    {
        $log = new RouteLog(Uuid::v7(), $this->vehicle(), null, new \DateTimeImmutable('2026-01-01'), new Destination($this->location('Б'), 1), RouteLogOrigin::Manual);
        $writeFromOutside = static function (object $object, string $property, mixed $value): void {
            $object->{$property} = $value;
        };

        $this->expectException(\Error::class);
        $writeFromOutside($log, 'id', Uuid::v7());
    }

    public function test_rejects_trip_to_same_location(): void
    {
        $this->expectException(AppException::class);
        new RouteLog(Uuid::v7(), $this->vehicle(), null, new \DateTimeImmutable('2026-01-01'), new Destination($this->location(' А '), 1), RouteLogOrigin::Manual);
    }

    #[DataProvider('invalidDistances')]
    public function test_rejects_non_positive_distance(int $distance): void
    {
        $this->expectException(AppException::class);
        new RouteLog(Uuid::v7(), $this->vehicle(), null, new \DateTimeImmutable('2026-01-01'), new Destination($this->location('Б'), $distance), RouteLogOrigin::Automatic);
    }

    /** @return iterable<string, array{int}> */
    public static function invalidDistances(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
    }

    public function test_rejects_fractional_distance(): void
    {
        $this->expectException(\TypeError::class);
        new RouteLog(Uuid::v7(), $this->vehicle(), null, new \DateTimeImmutable('2026-01-01'), new Destination($this->location('Б'), 1.5), RouteLogOrigin::Manual); // @phpstan-ignore-line
    }

    public function test_allows_trip_on_first_day_of_vehicle_history(): void
    {
        $vehicle = $this->vehicle('2026-01-01 12:00:00');

        $log = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-01 00:00:00'), new Destination($this->location('Б'), 1), RouteLogOrigin::Manual);

        self::assertSame('2026-01-01', $log->date->format('Y-m-d'));
    }

    public function test_rejects_trip_before_first_day_of_vehicle_history(): void
    {
        $vehicle = $this->vehicle('2026-01-02 00:00:00');

        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Дата поездки не может быть раньше начала истории автомобиля.');
        new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-01 23:59:59'), new Destination($this->location('Б'), 1), RouteLogOrigin::Manual);
    }

    public function test_allows_later_displayed_day_even_when_instant_is_earlier_than_predecessor(): void
    {
        $vehicle = $this->vehicle();
        $previous = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-10 23:30:00+00:00'), new Destination($this->location('Б'), 1), RouteLogOrigin::Manual);
        $date = new \DateTimeImmutable('2026-01-11 00:30:00+03:00');
        self::assertLessThan($previous->date->format('U.u'), $date->format('U.u'));

        $next = new RouteLog(Uuid::v7(), $vehicle, $previous, $date, new Destination($this->location('В'), 1), RouteLogOrigin::Manual);

        self::assertSame($date, $next->date);
        self::assertSame($previous, $next->previous);
    }

    public function test_rejects_earlier_displayed_day_even_when_instant_is_later_than_predecessor(): void
    {
        $vehicle = $this->vehicle();
        $previous = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-11 00:30:00+03:00'), new Destination($this->location('Б'), 1), RouteLogOrigin::Manual);
        $date = new \DateTimeImmutable('2026-01-10 23:30:00+00:00');
        self::assertGreaterThan($previous->date->format('U.u'), $date->format('U.u'));

        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Дата поездки не может быть раньше предыдущей.');
        new RouteLog(Uuid::v7(), $vehicle, $previous, $date, new Destination($this->location('В'), 1), RouteLogOrigin::Manual);
    }

    public function test_with_previous_keeps_destination_and_original_unchanged(): void
    {
        $vehicle = $this->vehicle();
        $first = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-01'), new Destination($this->location('Б'), 1), RouteLogOrigin::Manual);
        $destination = new Destination($this->location('В'), 2, 'Предприятие');
        $original = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-02'), $destination, RouteLogOrigin::Manual);
        $changed = $original->withPrevious($first);

        self::assertNotSame($original, $changed);
        self::assertSame($original->id, $changed->id);
        self::assertNull($original->previous);
        self::assertSame($first, $changed->previous);
        self::assertSame($destination, $changed->destination);
        self::assertSame('Предприятие', $changed->destination->enterprise);
        self::assertSame(2, $changed->distanceInKilometers());
        self::assertSame($first->destination->location, $changed->departure());
    }

    public function test_assert_departure_unchanged_accepts_an_equivalent_snapshot(): void
    {
        $vehicle = $this->vehicle();
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', 'Склад', 55.7, 37.6, Uuid::v7());
        $previous = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-01'), new Destination($location, 1), RouteLogOrigin::Automatic);
        $manual = new RouteLog(Uuid::v7(), $vehicle, $previous, new \DateTimeImmutable('2026-01-02'), new Destination($this->location('Б'), 1), RouteLogOrigin::Manual);
        $expected = Location::fromArray($location->jsonSerialize());

        $manual->assertDepartureUnchanged($expected);

        self::assertNotSame($location, $expected);
        self::assertSame($location, $manual->departure());
    }

    public function test_assert_departure_unchanged_rejects_changed_metadata_of_the_same_place(): void
    {
        $vehicle = $this->vehicle();
        $id = Uuid::v7();
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Ленина', '1', enterprise: 'Склад', id: $id);
        $previous = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-01'), new Destination($location, 1), RouteLogOrigin::Automatic);
        $manual = new RouteLog(Uuid::v7(), $vehicle, $previous, new \DateTimeImmutable('2026-01-02'), new Destination($this->location('Б'), 1), RouteLogOrigin::Manual);
        $expected = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Ленина', '1', enterprise: 'Офис', id: $id);
        self::assertTrue($manual->departure()->samePlace($expected));

        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Нельзя перестроить маршрут: изменится отправление ручной поездки. Исправьте её явно.');
        $manual->assertDepartureUnchanged($expected);
    }

    public function test_first_trip_departure_stays_initial_after_approvals_move_the_current_location(): void
    {
        $vehicle = $this->vehicle();
        $initial = $vehicle->currentLocation();
        $destination = CatalogLocationFixture::fromSnapshot($this->location('Б'));
        $first = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-01'), new Destination($destination->snapshot(), 1), RouteLogOrigin::Manual, $initial);
        $vehicle->approveRoute(new Route($vehicle, $first, $first), null, BigDecimal::of('20'), lastLocation: $destination);
        self::assertSame('Б', $vehicle->currentLocation()->city?->name);

        $historical = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-02'), new Destination($this->location('В'), 1), RouteLogOrigin::Manual, $initial);

        self::assertSame($initial, $historical->departure());
        self::assertSame($initial, (new Route($vehicle, $historical, $historical))->locationAt(new \DateTimeImmutable('2026-01-01')));
    }

    private function vehicle(string $initialAt = '2025-01-01'): Vehicle
    {
        return new Vehicle(Uuid::v7(), 'Модель', new RegistrationNumber('A123BC77'), new \DateTimeImmutable($initialAt), CatalogLocationFixture::fromSnapshot($this->location('А')), 100, BigDecimal::of('20'));
    }

    private function location(string $name): Location
    {
        return new Location('Россия', new Settlement($name, SettlementType::City), 'Ленина', '1');
    }
}
