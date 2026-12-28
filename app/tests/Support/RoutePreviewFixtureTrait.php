<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Waybills\Application\DTO\LocationViewDTOTransformer;
use App\Waybills\Application\DTO\WaybillPreviewTripDTO;
use App\Waybills\Application\DTO\WaybillRoutePreviewDTO;
use App\Waybills\Domain\Aggregate\Route\Route;

trait RoutePreviewFixtureTrait
{
    private function preview(Route $route): WaybillRoutePreviewDTO
    {
        $locations = new LocationViewDTOTransformer();
        $trips = [];
        foreach ($route->logs() as $trip) {
            $trips[] = new WaybillPreviewTripDTO(
                (string) $trip->id, $trip->date, $locations->fromLocation($trip->destination->location),
                $trip->distanceInKilometers(), $trip->origin->value, null,
            );
        }

        return new WaybillRoutePreviewDTO(
            $locations->fromLocation($route->predecessor()?->destination->location ?? $route->vehicle()->currentLocation()),
            $trips,
            [],
        );
    }
}
