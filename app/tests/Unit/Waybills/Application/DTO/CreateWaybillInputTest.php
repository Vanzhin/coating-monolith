<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\DTO;

use App\Waybills\Application\DTO\CreateWaybillInput;
use App\Waybills\Application\DTO\WaybillFuelInput;
use App\Waybills\Application\DTO\WaybillLocationInput;
use App\Waybills\Application\DTO\WaybillPeriodInput;
use App\Waybills\Application\DTO\WaybillRefuelingInput;
use App\Waybills\Application\DTO\WaybillTripInput;
use PHPUnit\Framework\TestCase;

final class CreateWaybillInputTest extends TestCase
{
    public function test_preserves_values_and_contains_only_application_dtos_and_scalars(): void
    {
        $from = new \DateTimeImmutable('2026-01-01 09:15:00+03:00');
        $to = new \DateTimeImmutable('2026-01-02 18:30:00+03:00');
        $period = new WaybillPeriodInput($from, $to);
        $location = new WaybillLocationInput(null, false, 'Старый адрес', null, '', 'г', null, '', '0', null, '0.000000000001', '0', ['city', 'cityType', 'street', 'house', 'latitude', 'longitude']);
        $trip = new WaybillTripInput(null, $from, $location, 0, 'manual', '', $to, $location, 0);
        $fuel = new WaybillFuelInput('', 'diesel');
        $refueling = new WaybillRefuelingInput('', $to, 'diesel', '0.000');
        $input = new CreateWaybillInput($period, 0, $fuel, true, [$refueling], [$period], 0, [$trip]);

        self::assertSame($from, $input->period->from);
        self::assertSame($to, $input->period->to);
        self::assertSame(0, $input->odometerEnd);
        self::assertSame(0, $input->number);
        self::assertTrue($input->routePresent);
        self::assertSame('', $input->fuel->remaining);
        self::assertSame('diesel', $input->fuel->type);
        self::assertSame('', $input->refuelings[0]->id);
        self::assertSame($to, $input->refuelings[0]->date);
        self::assertSame('diesel', $input->refuelings[0]->fuelType);
        self::assertSame('0.000', $input->refuelings[0]->quantity);
        self::assertSame([$period], $input->absences);
        self::assertSame([$trip], $input->trips);
        self::assertSame(0, $trip->distance);
        self::assertSame('manual', $trip->origin);
        self::assertSame('', $trip->pairId);
        self::assertSame($to, $trip->originalDate);
        self::assertSame($location, $trip->originalLocation);
        self::assertSame(0, $trip->originalDistance);
        self::assertFalse($location->linked);
        self::assertSame('Старый адрес', $location->seenAddress);
        self::assertNull($location->country);
        self::assertSame('', $location->city);
        self::assertSame('г', $location->cityType);
        self::assertNull($location->streetType);
        self::assertSame('', $location->street);
        self::assertSame('0', $location->house);
        self::assertNull($location->enterprise);
        self::assertSame('0.000000000001', $location->latitude);
        self::assertSame('0', $location->longitude);
        self::assertSame(['city', 'cityType', 'street', 'house', 'latitude', 'longitude'], $location->providedFields);
        $this->assertAllowedTree($input);
    }

    public function test_preserves_null_and_empty_collections_as_distinct_values(): void
    {
        $date = new \DateTimeImmutable('2026-01-01');
        $period = new WaybillPeriodInput($date, $date);
        $missing = new CreateWaybillInput($period, null, null, false, null, [], null, []);
        $empty = new CreateWaybillInput($period, null, null, false, [], [], null, []);
        $location = new WaybillLocationInput('id', true, '', '', null, null, '', null, null, '', '', null, ['country', 'streetType', 'enterprise', 'latitude']);
        $trip = new WaybillTripInput('id', $date, $location, 0, '', null, null, null, null);

        self::assertNull($missing->refuelings);
        self::assertSame([], $empty->refuelings);
        self::assertSame([], $missing->absences);
        self::assertSame([], $missing->trips);
        self::assertNull($missing->fuel);
        self::assertFalse($missing->routePresent);
        self::assertSame('', $location->country);
        self::assertSame('', $location->streetType);
        self::assertSame('', $location->latitude);
        self::assertNull($location->longitude);
        self::assertContains('latitude', $location->providedFields);
        self::assertNotContains('longitude', $location->providedFields);
        self::assertNull($trip->originalDate);
        self::assertNull($trip->originalLocation);
        self::assertNull($trip->originalDistance);
        $this->assertAllowedTree($missing);
        $this->assertAllowedTree($empty);
        $this->assertAllowedTree($trip);
    }

    private function assertAllowedTree(mixed $value): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->assertAllowedTree($item);
            }

            return;
        }

        if (!is_object($value)) {
            self::assertTrue(null === $value || is_scalar($value));

            return;
        }

        self::assertContains($value::class, [
            CreateWaybillInput::class,
            WaybillPeriodInput::class,
            WaybillFuelInput::class,
            WaybillRefuelingInput::class,
            WaybillTripInput::class,
            WaybillLocationInput::class,
            \DateTimeImmutable::class,
        ]);
        if (!$value instanceof \DateTimeImmutable) {
            foreach (get_object_vars($value) as $property) {
                $this->assertAllowedTree($property);
            }
        }
    }
}
