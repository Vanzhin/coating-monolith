<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\DriverProfile;

use App\Shared\Domain\Aggregate\ValueObject\PositiveNumber;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDestination;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class DriverDestinationTest extends TestCase
{
    public function test_rejects_fractional_kilometers(): void
    {
        $owner = (string) Uuid::v7();
        $details = new DriverDetails(FullName::of('Иванов', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595');
        $profile = new DriverProfile(Uuid::v7(), $owner, $details);
        $address = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Ленина', '1');
        $location = new CatalogLocation(Uuid::v7(), $profile, $address, new \DateTimeImmutable());

        $this->expectException(AppException::class);
        new DriverDestination(Uuid::v7(), $location, new PositiveNumber(1.5));
    }
}
