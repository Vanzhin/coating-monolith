<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Vehicle\FuelType;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Aggregate\Waybill\WaybillPeriod;

final readonly class WaybillDTOTransformer
{
    public function __construct(private LocationViewDTOTransformer $locations = new LocationViewDTOTransformer())
    {
    }

    public function departureOf(Waybill $waybill, ?RouteLog $previous): Location
    {
        return ($waybill->isLocked() ? ($waybill->approvedDeparture() ?? $waybill->route()->first()?->departure()) : null)
            ?? $previous?->destination->location ?? $waybill->vehicle()->currentLocation();
    }

    /** @param array<string, LocationViewDTO> $locations */
    public function fromWaybill(Waybill $waybill, int $version, ?RouteLog $previous = null, ?Location $departure = null, array $locations = [], ?Location $firstTripDeparture = null): WaybillDTO
    {
        $previous ??= $waybill->hasRoute() ? $waybill->route()->predecessor() : null;
        $fuel = $waybill->fuelOrNull();
        $vehicle = $waybill->vehicle();
        $editError = null;
        try {
            $waybill->assertEditable();
        } catch (AppException $exception) {
            $editError = $exception->getMessage();
        }
        $trips = [];
        foreach ($waybill->hasRoute() ? $waybill->routeOdometers() : [] as $index => $entry) {
            $trip = $entry->routeLog;
            $tripDeparture = 0 === $index && !$waybill->isLocked() && null !== $firstTripDeparture
                ? $firstTripDeparture : $waybill->departureOf($trip);
            $trips[] = new WaybillTripDetailsDTO(
                new WaybillPreviewTripDTO((string) $trip->id, $trip->date, $this->locations->fromLocation($trip->destination->location), $trip->distanceInKilometers(), $trip->origin->value, null),
                $this->locations->fromLocation($tripDeparture),
                $entry->start,
                $entry->end,
                $trip->destination->enterprise,
            );
        }
        $driver = $waybill->driver();
        $refilled = $waybill->fuelRefilledOrNull();
        $consumed = null !== $refilled && null !== $fuel?->remainingOrNull() ? $waybill->fuelConsumed() : null;
        $distance = null === $waybill->odometerEndOrNull() ? null : $waybill->distance();

        return new WaybillDTO(
            $waybill->getId(), $waybill->vehicleId(), $version, $waybill->getNumber(), $waybill->isLocked(), $editError,
            $waybill->odometerStart(), $waybill->odometerEndOrNull(), (string) $waybill->fuelStart(), $fuel?->remainingOrNull(),
            $fuel?->type(), $fuel?->refuelingsOrNull()?->total(), $vehicle->getConsumptionRate()?->value(),
            $waybill->vehicleModel(), $waybill->vehicleType()?->value, $waybill->vehicleRegistrationNumber()->value(),
            $waybill->driver()?->fullName->fullString(), array_map(static fn (FuelType $type): string => $type->value, $waybill->vehicleFuelTypes()),
            $vehicle->getDefaultFuelType()->value, $this->locations->fromLocation($departure ?? $this->departureOf($waybill, $previous)),
            $previous?->date, new WaybillPeriodInput($waybill->period()->from(), $waybill->period()->to()), $trips,
            array_map(static fn ($operation): WaybillRefuelingInput => new WaybillRefuelingInput((string) $operation->id, $operation->date, $operation->fuelType->value, (string) $operation->change), $waybill->refuelingOperations()->all()),
            array_map(static fn (WaybillPeriod $absence): WaybillPeriodInput => new WaybillPeriodInput($absence->from(), $absence->to()), $waybill->absences()),
            $locations,
            $driver?->fullName->short(),
            $driver?->licenseNumber->formatted(),
            $driver?->licenseIssuedAt,
            $driver?->snils->formatted(),
            $distance,
            null === $refilled ? null : (string) $refilled,
            null === $consumed ? null : (string) $consumed,
            null === $distance ? null : $waybill->consumptionByNorm(),
            array_map(static fn (FuelType $type): string => $type->value, $waybill->refueledFuelTypes()),
            null === ($saved = $waybill->fuelSaved()) ? null : (string) $saved,
            null === ($excess = $waybill->fuelExcess()) ? null : (string) $excess,
        );
    }
}
