<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Waybill;

use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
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
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class WaybillFuelDeviationTest extends TestCase
{
    #[DataProvider('deviations')]
    public function test_saved_and_excess_fuel_keep_decimal_precision(string $initial, ?string $saved, ?string $excess): void
    {
        $waybill = $this->waybill($initial);

        self::assertSame($saved, null === ($value = $waybill->fuelSaved()) ? null : (string) $value);
        self::assertSame($excess, null === ($value = $waybill->fuelExcess()) ? null : (string) $value);
    }

    /** @return iterable<string, array{string, ?string, ?string}> */
    public static function deviations(): iterable
    {
        yield 'saved' => ['30.5', '0.5', null];
        yield 'equal' => ['31', null, null];
        yield 'precise excess' => ['31.00000000000000000001', null, '0.00000000000000000001'];
    }

    public function test_missing_odometer_or_norm_does_not_produce_deviation(): void
    {
        $waybill = $this->waybill('30.5');
        (new \ReflectionProperty(Waybill::class, 'odometerEnd'))->setValue($waybill, null);
        self::assertNull($waybill->fuelSaved());
        self::assertNull($waybill->fuelExcess());

        $waybill = $this->waybill('30.5');
        $waybill->vehicle()->setConsumptionRate(null);
        self::assertNull($waybill->fuelSaved());
        self::assertNull($waybill->fuelExcess());
    }

    private function waybill(string $initial): Waybill
    {
        $base = new Location('Россия', new Settlement('Москва', SettlementType::City), 'База', '1');
        $vehicle = new Vehicle(Uuid::v7(), 'Модель', new RegistrationNumber('A123BC77'), new \DateTimeImmutable('2025-01-01'), \App\Tests\Unit\Waybills\Domain\CatalogLocationFixture::fromSnapshot($base), 100, BigDecimal::of($initial), new PositiveNumber(10));
        $destination = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Клиент', '2');
        $trip = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-10'), new Destination($destination, 10), RouteLogOrigin::Manual);

        return Waybill::create(Uuid::v7(), 1, $vehicle, WaybillPeriod::fromDates(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')), 110, new Fuel($initial, 30, new Refuelings(), 'АИ-95'), new Route($vehicle, $trip, $trip));
    }
}
