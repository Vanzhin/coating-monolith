<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\Location;

use App\Shared\Domain\Aggregate\Aggregate;
use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDestination;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Route\Location as LocationSnapshot;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Route\StreetType;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Symfony\Component\Uid\Uuid;

class Location extends Aggregate
{
    private string $country;
    private string $city;
    private ?SettlementType $cityType = null;
    private string $street;
    private ?StreetType $streetType = null;
    private string $house;
    private ?string $enterprise = null;
    private ?float $latitude = null;
    private ?float $longitude = null;
    private \DateTimeImmutable $createdAt;
    private \DateTimeImmutable $updatedAt;

    /** @var Collection<int, DriverDestination> */
    private Collection $destinations;

    public function __construct(
        private Uuid $id,
        private DriverProfile $profile,
        LocationSnapshot $address,
        \DateTimeImmutable $now,
    ) {
        $this->apply($address->validated());
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->destinations = new ArrayCollection();
        $this->profile->registerLocation($this);
    }

    public function change(LocationSnapshot $address, \DateTimeImmutable $now): void
    {
        $address->assertValidEnterprise();
        if ($address->isReference() || !$address->equals($this->snapshot())) {
            $address = $address->validated();
        }
        $this->apply($address);
        $this->updatedAt = $now;
    }

    public function snapshot(): LocationSnapshot
    {
        return LocationSnapshot::fromArray([
            'id' => (string) $this->id,
            'country' => $this->country,
            'city' => '' === $this->city ? null : ['name' => $this->city, 'type' => $this->cityType?->value],
            'street' => $this->street,
            'streetType' => $this->streetType?->value,
            'house' => $this->house,
            'enterprise' => $this->enterprise,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
        ]);
    }

    public function isOwnedBy(string $ownerId): bool
    {
        return $this->profile->isOwnedBy($ownerId);
    }

    public function belongsTo(DriverProfile $profile): bool
    {
        return $this->profile->getId() === $profile->getId();
    }

    public function addDestination(PositiveNumber $distance, ?DriverDestination $replaced = null): void
    {
        $this->profile->assertCanAddDestination($this, $replaced);
        $this->destinations->add(new DriverDestination(Uuid::v7(), $this, $distance));
    }

    public function removeDestination(DriverDestination $destination): void
    {
        $this->destinations->removeElement($destination);
    }

    /** @return list<DriverDestination> */
    public function destinations(): array
    {
        return array_values($this->destinations->toArray());
    }

    public function getId(): string
    {
        return (string) $this->id;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function apply(LocationSnapshot $address): void
    {
        $this->country = $address->country;
        $this->city = null === $address->city ? '' : $address->city->name;
        $this->cityType = $address->city?->type;
        $this->street = $address->street;
        $this->streetType = $address->streetType;
        $this->house = $address->house;
        $this->enterprise = $address->enterprise;
        $this->latitude = $address->latitude;
        $this->longitude = $address->longitude;
    }
}
