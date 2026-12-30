<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Vehicle;

use App\Shared\Domain\ValueObject\DateTimeInterval;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Tests\Support\WaybillDriverFixture;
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

final class ApprovedHistoricalLocationTest extends TestCase
{
    public function test_approved_waybill_preserves_incomplete_historical_destination(): void
    {
        $this->assertApprovedDestinationPreserved($this->historicalLocation(''));
    }

    public function test_approved_waybill_preserves_historical_street_spacing(): void
    {
        $this->assertApprovedDestinationPreserved($this->historicalLocation('Большая   Садовая'));
    }

    public function test_direct_call_rejects_new_incomplete_destination_without_mutation(): void
    {
        $vehicle = $this->vehicle();
        $initial = $vehicle->currentLocation();
        $trip = $this->trip($vehicle, $this->historicalLocation(''));

        try {
            $vehicle->approveRoute(new Route($vehicle, $trip, $trip), null, BigDecimal::of(25));
            self::fail('Неполная новая точка должна быть отклонена.');
        } catch (AppException) {
            self::assertSame($initial, $vehicle->currentLocation());
            self::assertSame(100, $vehicle->currentOdometer());
            self::assertTrue($vehicle->fuelRemaining()->isEqualTo(30));
        }
    }

    public function test_unapproved_waybill_cannot_confirm_a_route(): void
    {
        $vehicle = $this->vehicle();
        $trip = $this->trip($vehicle, $this->historicalLocation(''));
        $waybill = $this->restoredDraft($vehicle, $trip);

        $this->expectException(AppException::class);
        $vehicle->approveRoute($waybill->route(), null, BigDecimal::of(25), $waybill);
    }

    public function test_approved_waybill_cannot_confirm_another_route(): void
    {
        $vehicle = $this->vehicle();
        $trip = $this->trip($vehicle, $this->historicalLocation(''));
        $waybill = $this->restoredDraft($vehicle, $trip);
        $waybill->approve(Uuid::v7(), $vehicle);
        $otherTrip = $this->trip($vehicle, $this->historicalLocation(''));

        $this->expectException(AppException::class);
        $vehicle->approveRoute(new Route($vehicle, $otherTrip, $otherTrip), null, BigDecimal::of(25), $waybill);
    }

    public function test_approved_waybill_cannot_confirm_another_vehicle(): void
    {
        $vehicle = $this->vehicle();
        $waybill = $this->restoredDraft($vehicle, $this->trip($vehicle, $this->historicalLocation('')));
        $waybill->approve(Uuid::v7(), $vehicle);
        $otherVehicle = $this->vehicle();
        $otherTrip = $this->trip($otherVehicle, $this->historicalLocation(''));

        $this->expectException(AppException::class);
        $otherVehicle->approveRoute(new Route($otherVehicle, $otherTrip, $otherTrip), null, BigDecimal::of(25), $waybill);
    }

    private function assertApprovedDestinationPreserved(Location $historical): void
    {
        $vehicle = $this->vehicle();
        $trip = $this->trip($vehicle, $historical);
        $waybill = $this->restoredDraft($vehicle, $trip);
        $waybill->setTrips($trip);
        $waybill->approve(Uuid::v7(), $vehicle);

        $vehicle->approveRoute($waybill->route(), null, BigDecimal::of(25), $waybill);

        self::assertSame($historical, $waybill->trips()[0]->destination->location);
        self::assertSame($historical, $vehicle->currentLocation());
        self::assertSame(101, $vehicle->currentOdometer());
        self::assertTrue($vehicle->fuelRemaining()->isEqualTo(25));
    }

    private function restoredDraft(Vehicle $vehicle, RouteLog $trip): Waybill
    {
        $base = $vehicle->initialLocation();
        $vehicle->enter(WaybillDriverFixture::withBase(Uuid::v7(), 'owner', new DriverDetails(FullName::of('Иванов', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'), $base));
        $waybill = Waybill::createDraft(Uuid::v7(), 1, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')));
        // Имитируем загрузку сохранённого черновика до восстановления его поездок.
        (new \ReflectionProperty(Waybill::class, 'routePresent'))->setValue($waybill, true);
        (new \ReflectionProperty(Waybill::class, 'odometerEnd'))->setValue($waybill, 101);
        $waybill->restoreTrips($trip);
        $waybill->revise($waybill->period(), 101, new Fuel(30, 25, new Refuelings(), 'АИ-95'), $waybill->route());

        return $waybill;
    }

    private function trip(Vehicle $vehicle, Location $location): RouteLog
    {
        return new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-10'), new Destination($location, 1), RouteLogOrigin::Manual);
    }

    private function historicalLocation(string $street): Location
    {
        return Location::fromArray([
            'country' => 'Россия',
            'city' => ['name' => 'Москва', 'type' => SettlementType::City->value],
            'street' => $street,
            'house' => '1',
        ]);
    }

    private function vehicle(): Vehicle
    {
        return new Vehicle(Uuid::v7(), 'Модель', new RegistrationNumber('A123BC77'), new \DateTimeImmutable('2025-01-01'), new Location('Россия', new Settlement('Москва', SettlementType::City), 'Ленина', '1'), 100, BigDecimal::of(30));
    }
}
