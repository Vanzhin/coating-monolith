<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Waybills\Application\DTO\CreateWaybillInput;
use App\Waybills\Application\DTO\RefuelingInputs;
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\DTO\WaybillFuelInput;
use App\Waybills\Application\DTO\WaybillLocationInput;
use App\Waybills\Application\DTO\WaybillPeriodInput;
use App\Waybills\Application\DTO\WaybillRefuelingInput;
use App\Waybills\Application\DTO\WaybillTripInput;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillCommand;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Waybill\Fuel\Fuel;
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;

trait CreateWaybillFixtureTrait
{
    /** @param list<WaybillPeriod> $absences */
    private function createWaybillInput(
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
    ): CreateWaybillInput {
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

        return new CreateWaybillInput(
            new WaybillPeriodInput($period->from(), $period->to()),
            $odometerEnd,
            $fuelInput,
            $routePresent,
            $refuelingInputs,
            array_map(static fn (WaybillPeriod $absence): WaybillPeriodInput => new WaybillPeriodInput($absence->from(), $absence->to()), $absences),
            $number,
            array_map(fn (TripInput $trip): WaybillTripInput => new WaybillTripInput(
                null === $trip->id ? null : (string) $trip->id,
                $trip->date,
                $this->waybillLocationInput($trip->destination->location),
                $trip->destination->distance,
                $trip->origin->value,
                null === $trip->pairId ? null : (string) $trip->pairId,
                $trip->originalDate,
                null === $trip->originalDestination ? null : $this->waybillLocationInput($trip->originalDestination->location),
                $trip->originalDestination?->distance,
            ), $trips),
        );
    }

    private function waybillLocationInput(Location $location): WaybillLocationInput
    {
        return new WaybillLocationInput(
            null === $location->id ? null : (string) $location->id,
            null !== $location->id,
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
    private function createWaybill(string $vehicleId, WaybillPeriod $period, ?int $odometerEnd = null, ?Fuel $fuel = null, bool $routePresent = false, ?int $expectedOdometerStart = null, ?string $expectedFuelStart = null, ?RefuelingInputs $refuelings = null, array $absences = [], ?int $number = null, TripInput ...$trips): string
    {
        $input = $this->createWaybillInput($period, $odometerEnd, $fuel, $routePresent, $expectedOdometerStart, $expectedFuelStart, $refuelings, $absences, $number, ...$trips);
        $result = $this->commands->execute(new CreateWaybillCommand($vehicleId, $input));
        self::assertTrue($result->isSuccess(), $result->getError()->message ?? '');
        self::assertNull($result->getError());
        self::assertNotNull($result->getBody());

        return $result->getBody()->id;
    }
}
