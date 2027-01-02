<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Vehicle;

use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Exception\AppException;
use App\Tests\Support\WaybillDriverFixture;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Route;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\RegistrationNumber;
use App\Waybills\Domain\Aggregate\Vehicle\Vehicle;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class VehicleDriverTest extends TestCase
{
    public function test_driver_can_enter_a_free_vehicle_and_leave(): void
    {
        $vehicle = $this->vehicle();
        $driver = $this->driver($vehicle);

        self::assertNull($vehicle->driver());
        self::assertFalse($vehicle->isDrivenBy('owner'));
        $vehicle->enter($driver);
        self::assertSame($driver, $vehicle->driver());
        self::assertTrue($vehicle->isDrivenBy('owner'));
        self::assertFalse($vehicle->isDrivenBy('another'));
        $vehicle->leave($driver);
        self::assertNull($vehicle->driver());
    }

    public function test_occupied_vehicle_cannot_be_entered(): void
    {
        $vehicle = $this->vehicle();
        $driver = $this->driver($vehicle);
        $vehicle->enter($driver);

        try {
            $vehicle->enter($this->driver($vehicle));
            self::fail('Занятый автомобиль нельзя занять повторно.');
        } catch (AppException $exception) {
            self::assertStringContainsString('уже есть водитель', $exception->getMessage());
        }

        self::assertSame($driver, $vehicle->driver());
    }

    public function test_another_driver_cannot_leave_the_vehicle(): void
    {
        $vehicle = $this->vehicle();
        $driver = $this->driver($vehicle);
        $vehicle->enter($driver);

        try {
            $vehicle->leave($this->driver($vehicle));
            self::fail('Другой водитель не может освободить автомобиль.');
        } catch (AppException $exception) {
            self::assertStringContainsString('не находится', $exception->getMessage());
        }

        self::assertSame($driver, $vehicle->driver());
    }

    public function test_cannot_leave_a_free_vehicle(): void
    {
        $vehicle = $this->vehicle();

        $this->expectException(AppException::class);
        $this->expectExceptionMessage('не находится');
        $vehicle->leave($this->driver($vehicle));
    }

    public function test_another_driver_can_enter_after_the_first_leaves(): void
    {
        $vehicle = $this->vehicle();
        $first = $this->driver($vehicle);
        $second = $this->driver($vehicle);
        $vehicle->enter($first);
        $vehicle->leave($first);

        $vehicle->enter($second);

        self::assertSame($second, $vehicle->driver());
    }

    public function test_driver_change_keeps_the_approved_current_location(): void
    {
        $vehicle = $this->vehicle();
        $first = $this->driver($vehicle);
        $vehicle->enter($first);
        $destination = \App\Tests\Unit\Waybills\Domain\CatalogLocationFixture::fromSnapshot($this->location('Новое место'));
        $trip = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-02'), new Destination($destination->snapshot(), 5), RouteLogOrigin::Manual);
        $vehicle->approveRoute(new Route($vehicle, $trip, $trip), null, BigDecimal::of('30'), lastLocation: $destination);

        $vehicle->leave($first);
        $second = $this->driver($vehicle);
        $vehicle->enter($second);

        self::assertSame($second, $vehicle->driver());
        self::assertSame('Новое место', $vehicle->currentLocation()->city?->name);
        self::assertSame((string) $destination->getId(), (string) $vehicle->currentLocation()->id);
    }

    private function vehicle(): Vehicle
    {
        return new Vehicle(
            Uuid::v7(), 'Модель', new RegistrationNumber('A123BC77'),
            new \DateTimeImmutable('2025-01-01'), \App\Tests\Unit\Waybills\Domain\CatalogLocationFixture::fromSnapshot($this->location('База')), 100, BigDecimal::of('30'),
        );
    }

    private function driver(Vehicle $vehicle): DriverProfile
    {
        return WaybillDriverFixture::withBase(
            Uuid::v7(), 'owner',
            new DriverDetails(FullName::of('Водитель', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'),
            $this->location('База'),
        );
    }

    private function location(string $name): Location
    {
        return new Location('Россия', new Settlement($name, SettlementType::City), 'Ленина', '1');
    }
}
