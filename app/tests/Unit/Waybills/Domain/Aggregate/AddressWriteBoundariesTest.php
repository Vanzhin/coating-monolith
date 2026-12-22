<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate;

use App\Shared\Domain\ValueObject\DateTimeInterval;
use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\RegistrationNumber;
use App\Waybills\Domain\Aggregate\Vehicle\Vehicle;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class AddressWriteBoundariesTest extends TestCase
{
    public function test_catalog_rejects_restored_incomplete_address_on_creation(): void
    {
        $this->expectException(AppException::class);
        new CatalogLocation(Uuid::v7(), 'owner', $this->legacy(), new \DateTimeImmutable());
    }

    public function test_catalog_restores_legacy_and_rejects_incomplete_change(): void
    {
        $catalog = new CatalogLocation(Uuid::v7(), 'owner', $this->complete('1'), new \DateTimeImmutable());
        $this->setProperty($catalog, 'street', '');
        $this->setProperty($catalog, 'house', '');
        $old = $catalog->snapshot();
        self::assertSame('', $old->street);
        $catalog->change($old, new \DateTimeImmutable());

        try {
            $catalog->change($this->legacy(), new \DateTimeImmutable());
            self::fail('Неполное изменение адреса должно быть отклонено.');
        } catch (AppException) {
            self::assertTrue($old->hasSameSnapshot($catalog->snapshot()));
        }
    }

    public function test_vehicle_rejects_restored_incomplete_initial_location(): void
    {
        $this->expectException(AppException::class);
        $this->vehicle($this->legacy());
    }

    public function test_profile_rejects_restored_incomplete_location_on_creation(): void
    {
        $this->expectException(AppException::class);
        new DriverProfile(Uuid::v7(), 'owner', $this->details(), $this->legacy());
    }

    public function test_profile_preserves_legacy_destinations_and_rejects_new_incomplete_address(): void
    {
        $base = $this->complete('1');
        $profile = new DriverProfile(Uuid::v7(), 'owner', $this->details(), $base);
        $old = new Destination($this->legacy(), 10);
        $this->setProperty($profile, 'routeSettings', new RouteSettings($base, $old));
        $profile->changeRouteSettings($base, new Destination($old->location, 20));
        self::assertTrue($old->location->hasSameSnapshot($profile->getDestinations()[0]->location));

        try {
            $profile->replaceDestinations(new Destination($this->legacy('Другая'), 10));
            self::fail('Новое неполное направление должно быть отклонено.');
        } catch (AppException) {
            self::assertSame($old->location, $profile->getDestinations()[0]->location);
        }
    }

    public function test_profile_cannot_duplicate_a_legacy_destination(): void
    {
        $base = $this->complete('1');
        $profile = new DriverProfile(Uuid::v7(), 'owner', $this->details(), $base);
        $old = new Destination($this->legacy(), 10);
        $this->setProperty($profile, 'routeSettings', new RouteSettings($base, $old));

        $this->expectException(AppException::class);
        $profile->replaceDestinations($old, $old);
    }

    public function test_profile_keeps_legacy_base_when_destinations_change(): void
    {
        $profile = new DriverProfile(Uuid::v7(), 'owner', $this->details(), $this->complete('1'));
        $legacy = $this->legacy();
        $this->setProperty($profile, 'routeSettings', new RouteSettings($legacy));
        $profile->replaceDestinations(new Destination($this->complete('2'), 10));
        self::assertTrue($legacy->hasSameSnapshot($profile->getBase()));

        try {
            $profile->changeBase($this->legacy('Другая'));
            self::fail('Изменённая неполная база должна быть отклонена.');
        } catch (AppException) {
            self::assertSame($legacy, $profile->getBase());
        }
    }

    public function test_profile_changes_base_and_destinations_atomically(): void
    {
        $first = $this->complete('1');
        $second = $this->complete('2');
        $profile = new DriverProfile(Uuid::v7(), 'owner', $this->details(), $first, new Destination($second, 10));
        $profile->changeRouteSettings($second, new Destination($first, 10));

        self::assertTrue($second->hasSameSnapshot($profile->getBase()));
        self::assertTrue($first->hasSameSnapshot($profile->getDestinations()[0]->location));
        self::assertSame(10, $profile->getDestinations()[0]->distance);
    }

    public function test_profile_rejects_unresolved_reference(): void
    {
        $this->expectException(AppException::class);
        new DriverProfile(Uuid::v7(), 'owner', $this->details(), Location::reference(Uuid::v7()));
    }

    public function test_waybill_preserves_restored_trip_but_rejects_new_incomplete_trip(): void
    {
        $vehicle = $this->vehicle($this->complete('1'));
        $vehicle->enter(new DriverProfile(Uuid::v7(), 'owner', $this->details(), $this->complete('1')));
        $draft = Waybill::createDraft(Uuid::v7(), 1, $vehicle, new DateTimeInterval(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')));
        $old = new RouteLog(Uuid::v7(), $vehicle, null, new \DateTimeImmutable('2026-01-10'), new Destination($this->legacy(), 10), RouteLogOrigin::Manual);
        $this->setProperty($draft, 'routePresent', true);
        $this->setProperty($draft, 'odometerEnd', 10);
        $draft->restoreTrips($old);
        $draft->setTrips($old);
        self::assertSame($old, $draft->trips()[0]);

        $edited = new RouteLog($old->id, $vehicle, null, $old->date, new Destination($this->legacy('Другая'), 10), RouteLogOrigin::Manual);
        try {
            $draft->setTrips($edited);
            self::fail('Изменённый неполный адрес должен быть отклонён.');
        } catch (AppException) {
            self::assertSame([$old], $draft->trips());
        }

        $new = new RouteLog(Uuid::v7(), $vehicle, $old, new \DateTimeImmutable('2026-01-11'), new Destination($this->legacy('Другая'), 5), RouteLogOrigin::Manual);
        try {
            $draft->setTrips($old, $new);
            self::fail('Новая поездка с неполным адресом должна быть отклонена.');
        } catch (AppException) {
            self::assertSame([$old], $draft->trips());
        }
    }

    private function legacy(string $country = 'Россия'): Location
    {
        return Location::fromArray(['country' => $country, 'city' => null, 'street' => '', 'house' => '']);
    }

    private function complete(string $house): Location
    {
        return new Location('Россия', new Settlement('Екатеринбург', SettlementType::City), 'Ленина', $house);
    }

    private function vehicle(Location $location): Vehicle
    {
        return new Vehicle(Uuid::v7(), 'Модель', new RegistrationNumber('A123BC77'), new \DateTimeImmutable('2026-01-01'), $location, 0, BigDecimal::zero());
    }

    private function details(): DriverDetails
    {
        return new DriverDetails(FullName::of('Иванов', 'Иван'), '00 00 000000', new \DateTimeImmutable('2020-01-01'), '000-000-000 00');
    }

    private function setProperty(object $object, string $name, mixed $value): void
    {
        (new \ReflectionProperty($object, $name))->setValue($object, $value);
    }
}
