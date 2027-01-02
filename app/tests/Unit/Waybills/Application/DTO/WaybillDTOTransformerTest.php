<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\DTO;

use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Domain\ValueObject\DateTimeInterval;
use App\Shared\Domain\ValueObject\FullName;
use App\Waybills\Application\DTO\WaybillDTOTransformer;
use App\Waybills\Application\DTO\WaybillPreviewTripDTO;
use App\Waybills\Application\DTO\WaybillTripDetailsDTO;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Route;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\FuelOperation;
use App\Waybills\Domain\Aggregate\Vehicle\FuelOperationType;
use App\Waybills\Domain\Aggregate\Vehicle\FuelType;
use App\Waybills\Domain\Aggregate\Vehicle\RefuelingOperations;
use App\Waybills\Domain\Aggregate\Vehicle\RegistrationNumber;
use App\Waybills\Domain\Aggregate\Vehicle\Vehicle;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Fuel;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Refuelings;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class WaybillDTOTransformerTest extends TestCase
{
    public function test_incomplete_draft_with_unknown_odometer_keeps_unknown_values(): void
    {
        $vehicle = $this->vehicle();
        $waybill = Waybill::createDraft(Uuid::v7(), 1, $vehicle, $this->period());
        // Исторический черновик, восстановленный из БД до заполнения конечного показания.
        (new \ReflectionProperty(Waybill::class, 'odometerEnd'))->setValue($waybill, null);

        $dto = (new WaybillDTOTransformer())->fromWaybill($waybill, 4);

        self::assertSame(4, $dto->version);
        self::assertNull($dto->odometerEnd);
        self::assertNull($dto->distance);
        self::assertNull($dto->fuelByNorm);
        self::assertNull($dto->fuelRefilled);
        self::assertNull($dto->fuelConsumed);
        self::assertNull($dto->fuelSaved);
        self::assertNull($dto->fuelExcess);
        self::assertSame([], $dto->refueledFuelTypes);
        self::assertSame([], $dto->trips);
        self::assertSame(10, $dto->consumptionRate);
    }

    public function test_zero_values_are_not_treated_as_unknown(): void
    {
        $vehicle = $this->vehicle('0');
        $waybill = Waybill::createDraft(Uuid::v7(), 1, $vehicle, $this->period());
        $waybill->reviseDraft($waybill->period(), null, new Fuel(0, 0, new Refuelings(), 'АИ-95'), null);

        $dto = (new WaybillDTOTransformer())->fromWaybill($waybill, 1);

        self::assertSame(100, $dto->odometerEnd);
        self::assertSame(0, $dto->distance);
        self::assertSame(0.0, $dto->fuelByNorm);
        self::assertSame('0', $dto->fuelRefilled);
        self::assertSame('0', $dto->fuelConsumed);
        self::assertSame(0, $dto->fuelRemaining);
    }

    public function test_missing_driver_rate_and_refueling_are_not_projected_as_zero(): void
    {
        $vehicle = $this->vehicle('30');
        $waybill = Waybill::createDraft(Uuid::v7(), 1, $vehicle, $this->period());
        $waybill->reviseDraft($waybill->period(), null, new Fuel(30, 20, null, 'АИ-95'), null);
        $driver = $vehicle->driver();
        $vehicle->leave($driver);
        $vehicle->setConsumptionRate(null);

        $dto = (new WaybillDTOTransformer())->fromWaybill($waybill, 1);

        self::assertNull($dto->driverName);
        self::assertNull($dto->driverShortName);
        self::assertNull($dto->licenseNumber);
        self::assertNull($dto->licenseIssuedAt);
        self::assertNull($dto->snils);
        self::assertNull($dto->consumptionRate);
        self::assertNull($dto->fuelByNorm);
        self::assertNull($dto->fuelRefilled);
        self::assertNull($dto->fuelConsumed);
        self::assertSame(0, $dto->distance);
    }

    public function test_projects_exact_fuel_driver_and_two_route_segments(): void
    {
        $vehicle = $this->vehicle();
        $vehicle->changeFuelTypes(FuelType::Ai95, FuelType::Ai95, FuelType::Ai92);
        $baseId = Uuid::v7();
        $oldBase = $this->location('База', null, 55.1, 37.1, $baseId);
        $actualBase = $this->location('База', null, 55.2, 37.2, $baseId);
        $client = $this->location('Клиент', 'Завод', 56.0, 38.0);
        $first = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-10 12:00'), new Destination($client, 5), RouteLogOrigin::Manual, $oldBase);
        $second = new RouteLog(Uuid::v7(), $vehicle, $first, new \DateTimeImmutable('2026-01-11 12:00'), new Destination($this->location('Склад'), 7, 'Терминал'), RouteLogOrigin::Manual);
        $waybill = Waybill::create(Uuid::v7(), 7, $vehicle, $this->waybillPeriod(), 112, new Fuel('30.00000000000000000001', 20, new Refuelings(), 'АИ-95'), new Route($vehicle, $first, $second));
        $operations = new RefuelingOperations(
            $this->refueling($vehicle, FuelType::Ai95, '12.12345678901234567890'),
            $this->refueling($vehicle, FuelType::Ai92, '0.00000000000000000001'),
            $this->refueling($vehicle, FuelType::Ai95, '0.1'),
        );
        $waybill->reviseDraftWithRefuelingOperations($waybill->period(), 112, $waybill->fuel(), $waybill->route(), $operations);

        $dto = (new WaybillDTOTransformer())->fromWaybill($waybill, 3, departure: $this->location('Отправление формы'), firstTripDeparture: $actualBase);

        self::assertSame($waybill->getId(), $dto->id);
        self::assertSame(7, $dto->number);
        self::assertSame('Отправление формы', $dto->departure->city);
        self::assertSame('Иванов Иван Иванович', $dto->driverName);
        self::assertSame('Иванов И. И.', $dto->driverShortName);
        self::assertSame('12 34 567890', $dto->licenseNumber);
        self::assertEquals(new \DateTimeImmutable('2020-01-02'), $dto->licenseIssuedAt);
        self::assertSame('112-233-445 95', $dto->snils);
        self::assertSame('30.00000000000000000001', $dto->fuelStart);
        self::assertSame('12.22345678901234567891', $dto->fuelRefilled);
        self::assertSame('22.22345678901234567892', $dto->fuelConsumed);
        self::assertSame(12, $dto->distance);
        self::assertSame(1.2, $dto->fuelByNorm);
        self::assertNull($dto->fuelSaved);
        self::assertSame('21.02345678901234567892', $dto->fuelExcess);
        self::assertSame(['АИ-95', 'АИ-92'], $dto->refueledFuelTypes);
        self::assertCount(2, $dto->trips);
        [$firstDto, $secondDto] = $dto->trips;
        self::assertInstanceOf(WaybillTripDetailsDTO::class, $firstDto);
        self::assertInstanceOf(WaybillPreviewTripDTO::class, $firstDto->trip);
        self::assertSame((string) $first->id, $firstDto->trip->id);
        self::assertSame(5, $firstDto->trip->distance);
        self::assertSame('Клиент', $firstDto->trip->location->city);
        self::assertSame('База', $firstDto->departure->city);
        self::assertSame(100, $firstDto->odometerStart);
        self::assertSame(105, $firstDto->odometerEnd);
        self::assertSame('Завод', $firstDto->enterprise);
        self::assertInstanceOf(WaybillTripDetailsDTO::class, $secondDto);
        self::assertSame((string) $second->id, $secondDto->trip->id);
        self::assertSame(7, $secondDto->trip->distance);
        self::assertSame('Клиент', $secondDto->departure->city);
        self::assertSame(56.0, $secondDto->departure->latitude);
        self::assertSame(38.0, $secondDto->departure->longitude);
        self::assertSame(105, $secondDto->odometerStart);
        self::assertSame(112, $secondDto->odometerEnd);
        self::assertSame('Терминал', $secondDto->enterprise);
        self::assertSame(55.2, $firstDto->departure->latitude);
        self::assertSame(37.2, $firstDto->departure->longitude);
    }

    public function test_locked_waybill_uses_frozen_departure_and_norm_but_current_vehicle_rate(): void
    {
        $vehicle = $this->vehicle();
        $first = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-10'), new Destination($this->location('Клиент'), 5), RouteLogOrigin::Manual);
        $second = new RouteLog(Uuid::v7(), $vehicle, $first, new \DateTimeImmutable('2026-01-11'), new Destination($this->location('Склад'), 7), RouteLogOrigin::Manual);
        $waybill = Waybill::create(Uuid::v7(), 1, $vehicle, $this->waybillPeriod(), 112, new Fuel('30.00000000000000000001', 20, new Refuelings(), 'АИ-95'), new Route($vehicle, $first, $second));
        $waybill->freezeDeparture($this->location('Утверждённая база', null, 55.3, 37.3));
        $waybill->lock();
        $vehicle->setConsumptionRate(new PositiveNumber(20));

        $newBase = $this->location('Новая база', null, 55.4, 37.4);
        $dto = (new WaybillDTOTransformer())->fromWaybill($waybill, 2, departure: $newBase, firstTripDeparture: $newBase);

        self::assertTrue($dto->locked);
        self::assertSame(20, $dto->consumptionRate);
        self::assertSame(1.2, $dto->fuelByNorm);
        self::assertSame('Утверждённая база', $dto->trips[0]->departure->city);
        self::assertSame(55.3, $dto->trips[0]->departure->latitude);
        self::assertSame(37.3, $dto->trips[0]->departure->longitude);
        self::assertSame('Клиент', $dto->trips[1]->departure->city);
    }

    public function test_legacy_locked_waybill_uses_the_previous_trip_when_departure_was_not_frozen(): void
    {
        $vehicle = $this->vehicle();
        $previous = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2025-12-31'), new Destination($this->location('Предыдущая'), 5), RouteLogOrigin::Manual);
        $trip = new RouteLog(Uuid::v7(), $vehicle, $previous, new \DateTimeImmutable('2026-01-10'), new Destination($this->location('Клиент'), 5), RouteLogOrigin::Manual);
        $waybill = Waybill::create(Uuid::v7(), 1, $vehicle, $this->waybillPeriod(), 105, new Fuel('30.00000000000000000001', 20, new Refuelings(), 'АИ-95'), new Route($vehicle, $trip, $trip));
        $waybill->lock();
        (new \ReflectionProperty(Waybill::class, 'approvedDeparture'))->setValue($waybill, null);

        self::assertSame('Предыдущая', (new WaybillDTOTransformer())->departureOf($waybill, null)->city?->name);
    }

    private function vehicle(string $fuel = '30.00000000000000000001'): Vehicle
    {
        $base = $this->location('База');
        $driver = new DriverProfile(Uuid::v7(), 'owner', new DriverDetails(FullName::of('Иванов', 'Иван', 'Иванович'), '1234567890', new \DateTimeImmutable('2020-01-02'), '11223344595'));
        $catalogBase = new CatalogLocation(Uuid::v7(), $driver, $base, new \DateTimeImmutable());
        $driver->changeBase($catalogBase);
        $vehicle = new Vehicle(Uuid::v7(), 'Модель', new RegistrationNumber('A123BC77'), new \DateTimeImmutable('2025-01-01'), $catalogBase, 100, BigDecimal::of($fuel), new PositiveNumber(10));
        $vehicle->enter($driver);

        return $vehicle;
    }

    private function location(string $city, ?string $enterprise = null, ?float $latitude = null, ?float $longitude = null, ?Uuid $id = null): Location
    {
        return new Location('Россия', new Settlement($city, SettlementType::City), 'Транспортная', '1', $enterprise, $latitude, $longitude, $id);
    }

    private function period(): DateTimeInterval
    {
        return new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31 23:59'));
    }

    private function waybillPeriod(): WaybillPeriod
    {
        return new WaybillPeriod($this->period());
    }

    private function refueling(Vehicle $vehicle, FuelType $type, string $amount): FuelOperation
    {
        return new FuelOperation(Uuid::v7(), $vehicle, new \DateTimeImmutable('2026-01-10 12:00'), $type, BigDecimal::of($amount), FuelOperationType::Refueling);
    }
}
