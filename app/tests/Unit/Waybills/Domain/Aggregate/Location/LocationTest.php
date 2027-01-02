<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Location;

use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location;
use App\Waybills\Domain\Aggregate\Route\Location as LocationSnapshot;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Route\StreetType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class LocationTest extends TestCase
{
    public function test_ownership_is_determined_by_profile(): void
    {
        $address = new LocationSnapshot('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1');
        $profile = $this->profile('owner');
        $location = new Location(Uuid::v7(), $profile, $address, new \DateTimeImmutable());

        self::assertTrue($location->isOwnedBy('owner'));
        self::assertFalse($location->isOwnedBy('other'));
        self::assertTrue($location->belongsTo($profile));
        self::assertFalse($location->belongsTo($this->profile('other')));
    }

    public function test_unchanged_address_cannot_bypass_enterprise_length_validation(): void
    {
        $address = new LocationSnapshot('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1');
        $location = new Location(Uuid::v7(), $this->profile('owner'), $address, new \DateTimeImmutable());
        $invalid = LocationSnapshot::fromArray([...$location->snapshot()->jsonSerialize(), 'enterprise' => str_repeat('Я', 256)]);

        $this->expectException(AppException::class);
        $location->change($invalid, new \DateTimeImmutable());
    }

    public function test_street_type_survives_creation_and_editing(): void
    {
        $city = new Settlement('Москва', SettlementType::City);
        $location = new Location(Uuid::v7(), $this->profile('owner'), new LocationSnapshot('Россия', $city, 'Лесная', '1', 'Склад', 0.0, 0.0, streetType: StreetType::Street), new \DateTimeImmutable());
        self::assertSame(StreetType::Street, $location->snapshot()->streetType);

        $location->change(new LocationSnapshot('Россия', $city, 'Лесная', '1', 'Склад', 0.0, 0.0, streetType: StreetType::Avenue), new \DateTimeImmutable());
        self::assertSame(StreetType::Avenue, $location->snapshot()->streetType);
        self::assertSame(0.0, $location->snapshot()->latitude);
        self::assertSame('Склад', $location->snapshot()->enterprise);
    }

    public function test_stores_owner_snapshot_and_modification_dates(): void
    {
        $id = Uuid::v7();
        $createdAt = new \DateTimeImmutable('2026-01-01 10:00:00');
        $updatedAt = new \DateTimeImmutable('2026-01-02 11:00:00');
        $location = new Location($id, $this->profile('owner'), new LocationSnapshot('Россия', new Settlement('Екаетринбург', SettlementType::City), 'Ленина', '1', 'Склад', 56.8, 60.6), $createdAt);

        $location->change(new LocationSnapshot('Россия', new Settlement('Екатеринбург', SettlementType::City), 'Ленина', '1', 'Склад', 56.8, 60.6), $updatedAt);
        $snapshot = $location->snapshot();

        self::assertSame((string) $id, $location->getId());
        self::assertTrue($location->isOwnedBy('owner'));
        self::assertFalse($location->isOwnedBy('other'));
        self::assertSame($createdAt, $location->createdAt());
        self::assertSame($updatedAt, $location->updatedAt());
        self::assertTrue($id->equals($snapshot->id));
        self::assertSame('Екатеринбург', $snapshot->city?->name);
        self::assertSame('Склад', $snapshot->enterprise);
        self::assertSame(56.8, $snapshot->latitude);
        self::assertSame(60.6, $snapshot->longitude);
    }

    private function profile(string $owner): DriverProfile
    {
        $details = new DriverDetails(FullName::of('Иванов', 'Иван'), '1234567890', new \DateTimeImmutable('2020-01-01'), '11223344595');

        return new DriverProfile(Uuid::v7(), $owner, $details);
    }
}
