<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Waybills\Application\DTO\RefuelingInputs;
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\DTO\WaybillFuelInput;
use App\Waybills\Application\DTO\WaybillInput;
use App\Waybills\Application\DTO\WaybillLocationInput;
use App\Waybills\Application\DTO\WaybillPeriodInput;
use App\Waybills\Application\DTO\WaybillRefuelingInput;
use App\Waybills\Application\DTO\WaybillTripInput;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Fuel;
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;

trait CreateWaybillFixtureTrait
{
    /** @param list<WaybillPeriod> $absences */
    private static function createWaybillInput(
        WaybillPeriod $period,
        ?int $odometerEnd = null,
        ?Fuel $fuel = null,
        bool $routePresent = false,
        ?int $expectedOdometerStart = null,
        ?string $expectedFuelStart = null,
        ?RefuelingInputs $refuelings = null,
        array $absences = [],
        ?int $number = null,
        TripInput ...$trips,
    ): WaybillInput {
        $legacy = $fuel?->refuelingsOrNull();
        $fuelInput = null === $fuel ? null : new WaybillFuelInput(
            $fuel->remainingOrNull(), $fuel->type(),
            null !== $legacy, (string) ($legacy?->total() ?? 0),
            array_map(static fn ($entry): WaybillRefuelingInput => new WaybillRefuelingInput(null, $entry->date(), $fuel->type(), (string) $entry->quantity()->value()), $legacy?->entries() ?? []),
        );
        $refuelingInputs = null === $refuelings ? null : array_map(
            static fn ($entry): WaybillRefuelingInput => new WaybillRefuelingInput(null === $entry->id ? null : (string) $entry->id, $entry->date, $entry->fuelType->value, (string) $entry->quantity),
            $refuelings->items,
        );

        return new WaybillInput(
            new WaybillPeriodInput($period->from(), $period->to()),
            $odometerEnd,
            $fuelInput,
            $routePresent,
            $refuelingInputs,
            array_map(static fn (WaybillPeriod $absence): WaybillPeriodInput => new WaybillPeriodInput($absence->from(), $absence->to()), $absences),
            $number,
            array_map(static fn (TripInput $trip): WaybillTripInput => new WaybillTripInput(
                null === $trip->id ? null : (string) $trip->id,
                $trip->date,
                self::waybillLocationInput($trip->destination->location),
                $trip->destination->distance,
                $trip->origin->value,
                null === $trip->pairId ? null : (string) $trip->pairId,
                $trip->originalDate,
                null === $trip->originalDestination ? null : self::waybillLocationInput($trip->originalDestination->location),
                $trip->originalDestination?->distance,
            ), $trips),
        );
    }

    private static function waybillLocationInput(Location $location): WaybillLocationInput
    {
        return new WaybillLocationInput(
            null === $location->id ? null : (string) $location->id,
            $location->isReference(),
            '',
            $location->country,
            $location->city?->name,
            $location->city?->type?->value,
            $location->streetType?->value,
            $location->street,
            $location->house,
            $location->enterprise,
            null === $location->latitude ? null : (string) $location->latitude,
            null === $location->longitude ? null : (string) $location->longitude,
            ['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'],
        );
    }

    /** @param list<WaybillPeriod> $absences */
    private static function updateWaybillCommand(string $waybillId, int $expectedVersion, WaybillPeriod $period, ?int $odometerEnd, ?Fuel $fuel, bool $routePresent, array $absences = [], ?RefuelingInputs $refuelings = null, ?int $number = null, TripInput ...$trips): UpdateWaybillCommand
    {
        return new UpdateWaybillCommand($waybillId, $expectedVersion, self::createWaybillInput($period, $odometerEnd, $fuel, $routePresent, null, null, $refuelings, $absences, $number, ...$trips));
    }
}
