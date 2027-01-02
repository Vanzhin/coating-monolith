<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Shared\Domain\ValueObject\FullName;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Location;
use Symfony\Component\Uid\Uuid;

final class WaybillDriverFixture
{
    public static function forOwner(string $owner): DriverProfile
    {
        return new DriverProfile(
            Uuid::v7(),
            $owner,
            new DriverDetails(FullName::of('Иванов', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595'),
        );
    }

    public static function withBase(Uuid $id, string $owner, DriverDetails $details, Location $base): DriverProfile
    {
        $profile = new DriverProfile($id, $owner, $details);
        $profile->changeBase(new CatalogLocation(Uuid::v7(), $profile, $base, new \DateTimeImmutable()));

        return $profile;
    }
}
