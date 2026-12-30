<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\DriverProfile;

use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\Location\Location;
use App\Waybills\Domain\Aggregate\Route\Destination;
use Symfony\Component\Uid\Uuid;

class DriverDestination
{
    public function __construct(
        private Uuid $id,
        private Location $location,
        private PositiveNumber $distance,
    ) {
        $this->assertWholeKilometers($distance);
    }

    public function locationId(): string
    {
        return $this->location->getId();
    }

    public function getId(): string
    {
        return (string) $this->id;
    }

    public function changeDistance(PositiveNumber $distance): void
    {
        $this->assertWholeKilometers($distance);
        if ($this->distance->value() != $distance->value()) {
            $this->distance = $distance;
        }
    }

    public function remove(): void
    {
        $this->location->removeDestination($this);
    }

    public function toDestination(): Destination
    {
        return new Destination($this->location->snapshot(), (int) $this->distance->value());
    }

    private function assertWholeKilometers(PositiveNumber $distance): void
    {
        $value = (float) $distance->value();
        if (!is_finite($value) || floor($value) !== $value) {
            throw new AppException('Расстояние до точки должно быть целым числом километров.');
        }
    }
}
