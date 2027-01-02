<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\Service;

use App\Shared\Domain\ValueObject\DateTimeInterval;
use App\Shared\Domain\ValueObject\FullName;
use App\Tests\Support\CreateWaybillFixtureTrait;
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\Service\WaybillValuesBuilder;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\RegistrationNumber;
use App\Waybills\Domain\Aggregate\Vehicle\Vehicle;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class WaybillDirectUpdateValuesTest extends TestCase
{
    use CreateWaybillFixtureTrait;

    public function test_direct_update_preserves_explicit_dates_and_location_snapshot(): void
    {
        $base = new Location('Россия', new Settlement('База', SettlementType::City), 'Транспортная', '1');
        $driver = new DriverProfile(Uuid::v7(), 'owner', new DriverDetails(FullName::of('Водитель', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'));
        $catalogBase = new CatalogLocation(Uuid::v7(), $driver, $base, new \DateTimeImmutable());
        $driver->changeBase($catalogBase);
        $vehicle = new Vehicle(Uuid::v7(), 'Модель', new RegistrationNumber('A123BC77'), new \DateTimeImmutable('2025-01-01'), $catalogBase, 100, BigDecimal::of(30));
        $vehicle->enter($driver);
        $waybill = Waybill::createDraft(Uuid::v7(), 1, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01 Europe/Berlin'), new \DateTimeImmutable('2026-01-31 Europe/Berlin')));
        $from = new \DateTimeImmutable('2026-01-01 08:00:00 UTC');
        $to = new \DateTimeImmutable('2026-01-31 18:00:00 UTC');
        $date = new \DateTimeImmutable('2026-01-10 12:30:00 UTC');
        $locationId = Uuid::v7();
        $location = new Location('Россия', new Settlement('Снимок', SettlementType::City), 'Новая', '5', id: $locationId);
        $period = WaybillPeriod::fromDates($from, $to);
        $input = self::createWaybillInput($period, routePresent: true, trips: new TripInput(null, $date, new Destination($location, 5)));

        $values = (new WaybillValuesBuilder())->buildForUpdate($input, $waybill);

        self::assertSame($from, $values->period->from());
        self::assertSame($to, $values->period->to());
        self::assertSame($date, $values->trips[0]->date);
        self::assertFalse($values->trips[0]->destination->location->isReference());
        self::assertSame((string) $locationId, (string) $values->trips[0]->destination->location->id);
        self::assertSame('Новая', $values->trips[0]->destination->location->street);
    }
}
