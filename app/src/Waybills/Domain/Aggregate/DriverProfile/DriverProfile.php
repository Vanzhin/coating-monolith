<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\DriverProfile;

use App\Shared\Domain\Aggregate\Aggregate;
use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\DestinationSelectionOutdatedException;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Symfony\Component\Uid\Uuid;

class DriverProfile extends Aggregate
{
    private ?CatalogLocation $baseLocation = null;

    /** @var Collection<int, CatalogLocation> */
    private Collection $locations;

    public function __construct(
        private Uuid $id,
        private readonly string $ownerId,
        private DriverDetails $driverDetails,
    ) {
        if ('' === trim($ownerId)) {
            throw new AppException('Укажите владельца карточки водителя.');
        }
        $this->locations = new ArrayCollection();
    }

    public function changeDriverDetails(DriverDetails $driverDetails): void
    {
        $this->driverDetails = $driverDetails;
    }

    public function registerLocation(CatalogLocation $location): void
    {
        $this->assertOwnLocation($location);
        if (!$this->locations->contains($location)) {
            $this->locations->add($location);
        }
    }

    public function changeBase(CatalogLocation $base): void
    {
        $this->assertOwnLocation($base);
        foreach ($this->getDestinations() as $destination) {
            if ($base->snapshot()->samePlace($destination->location)) {
                throw new AppException('Направление не может совпадать с базовой точкой.');
            }
        }
        $this->baseLocation = $base;
    }

    public function addDestination(CatalogLocation $location, PositiveNumber $distance): void
    {
        $this->assertOwnLocation($location);
        $location->addDestination($distance);
    }

    public function changeDestination(Uuid $originalLocationId, CatalogLocation $location, PositiveNumber $distance): void
    {
        [, $original] = $this->destinationByLocation($originalLocationId);
        $this->assertOwnLocation($location);
        if ($original->locationId() === $location->getId()) {
            $original->changeDistance($distance);

            return;
        }

        $location->addDestination($distance, $original);
        $original->remove();
    }

    public function removeDestination(Uuid $locationId): int
    {
        [$index, $destination] = $this->destinationByLocation($locationId);
        $destination->remove();

        return $index;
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

    public function getBase(): ?Location
    {
        return $this->baseLocation?->snapshot();
    }

    public function getRouteSettings(): RouteSettings
    {
        return new RouteSettings($this->getBase(), ...$this->getDestinations());
    }

    /** @return list<Destination> */
    public function getDestinations(): array
    {
        return array_map(static fn (DriverDestination $destination): Destination => $destination->toDestination(), $this->destinationRecords());
    }

    private function assertOwnLocation(CatalogLocation $location): void
    {
        if (!$location->belongsTo($this)) {
            throw new AppException('Адрес принадлежит другому профилю водителя.');
        }
    }

    public function assertCanAddDestination(CatalogLocation $location, ?DriverDestination $replaced = null): void
    {
        $this->assertOwnLocation($location);
        $address = $location->snapshot();
        if ($this->getBase()?->samePlace($address)) {
            throw new AppException('Направление не может совпадать с базовой точкой.');
        }
        foreach ($this->destinationRecords() as $destination) {
            if ($destination !== $replaced && $destination->toDestination()->location->samePlace($address)) {
                throw new AppException('Точка уже есть в «Моих адресах».');
            }
        }
    }

    /** @return array{int, DriverDestination} */
    private function destinationByLocation(Uuid $locationId): array
    {
        $matches = [];
        foreach ($this->destinationRecords() as $index => $destination) {
            if ($destination->locationId() === (string) $locationId) {
                $matches[] = [$index, $destination];
            }
        }
        if (1 !== count($matches)) {
            throw new DestinationSelectionOutdatedException();
        }

        return $matches[0];
    }

    /** @return list<DriverDestination> */
    private function destinationRecords(): array
    {
        $destinations = [];
        foreach ($this->locations as $location) {
            array_push($destinations, ...$location->destinations());
        }
        usort($destinations, static fn (DriverDestination $first, DriverDestination $second): int => strcmp($first->getId(), $second->getId()));

        return $destinations;
    }
}
