<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\DriverProfile;

use App\Shared\Domain\Aggregate\Aggregate;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use Symfony\Component\Uid\Uuid;

class DriverProfile extends Aggregate
{
    private RouteSettings $routeSettings;

    public function __construct(
        private Uuid $id,
        private readonly string $ownerId,
        private DriverDetails $driverDetails,
        Location $base,
        Destination ...$destinations,
    ) {
        if ('' === trim($ownerId)) {
            throw new AppException('Укажите владельца карточки водителя.');
        }
        $base = $base->validated();
        foreach ($destinations as $index => $destination) {
            $destinations[$index] = new Destination($destination->location->validated(), $destination->distance);
        }
        $this->routeSettings = new RouteSettings($base, ...$destinations);
    }

    public function changeDriverDetails(DriverDetails $driverDetails): void
    {
        $this->driverDetails = $driverDetails;
    }

    public function changeBase(Location $base): void
    {
        $this->changeRouteSettings($base, ...$this->routeSettings->destinations());
    }

    public function replaceDestinations(Destination ...$destinations): void
    {
        $this->changeRouteSettings($this->routeSettings->base, ...$destinations);
    }

    public function changeRouteSettings(Location $base, Destination ...$destinations): void
    {
        $base = $this->unchangedOrValidated($base, $this->routeSettings->base);
        $previous = array_map(static fn (Destination $destination): Location => $destination->location, $this->routeSettings->destinations());
        foreach ($destinations as $destinationIndex => $destination) {
            $address = $destination->location;
            $matched = false;
            foreach ($previous as $index => $original) {
                if (!$address->isReference() && $address->hasSameIdentity($original) && $address->equals($original)) {
                    unset($previous[$index]);
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $destinations[$destinationIndex] = new Destination($address->validated(), $destination->distance);
            }
        }
        $this->routeSettings = new RouteSettings($base, ...$destinations);
    }

    /** Существующие точки изменяются отдельно от настроек маршрута. */
    public static function routeWithLocationReferences(RouteSettings $settings): RouteSettings
    {
        $reference = static fn (Location $location): Location => null === $location->id ? $location : Location::reference($location->id);

        return new RouteSettings(
            $reference($settings->base),
            ...array_map(static fn (Destination $destination): Destination => new Destination($reference($destination->location), $destination->distance), $settings->destinations()),
        );
    }

    public static function assertNewDestination(RouteSettings $settings, Destination $destination): void
    {
        foreach ($settings->destinations() as $existing) {
            if ($existing->location->samePlace($destination->location)) {
                throw new AppException('Точка уже есть в «Моих маршрутах».');
            }
        }
    }

    private function unchangedOrValidated(Location $address, Location ...$previous): Location
    {
        if ($address->isReference()) {
            return $address->validated();
        }
        foreach ($previous as $original) {
            if ($address->hasSameIdentity($original) && $address->equals($original)) {
                return $address;
            }
        }

        return $address->validated();
    }

    public function isOwnedBy(string $ownerId): bool
    {
        return $this->ownerId === $ownerId;
    }

    public function getId(): string
    {
        return (string) $this->id;
    }

    public function getOwnerId(): string
    {
        return $this->ownerId;
    }

    public function getDriverDetails(): DriverDetails
    {
        return $this->driverDetails;
    }

    public function getBase(): Location
    {
        return $this->routeSettings->base;
    }

    public function getRouteSettings(): RouteSettings
    {
        return $this->routeSettings;
    }

    /** @return list<Destination> */
    public function getDestinations(): array
    {
        return $this->routeSettings->destinations();
    }
}
