<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Location;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\Location\Location;
use App\Waybills\Domain\Aggregate\Route\Location as LocationSnapshot;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Route\StreetType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class LocationTest extends TestCase
{
    public function test_owner_accepts_ulid_and_36_characters_without_uuid_validation(): void
    {
        $address = new LocationSnapshot('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1');
        foreach (['01ARZ3NDEKTSV4RRFFQ69G5FAV', str_repeat('x', 36)] as $owner) {
            self::assertTrue((new Location(Uuid::v7(), $owner, $address, new \DateTimeImmutable()))->isOwnedBy($owner));
        }
    }

    public function test_owner_rejects_more_than_36_characters(): void
    {
        $this->expectException(AppException::class);
        new Location(Uuid::v7(), str_repeat('я', 37), new LocationSnapshot('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1'), new \DateTimeImmutable());
    }

    public function test_unchanged_address_cannot_bypass_enterprise_length_validation(): void
    {
        $address = new LocationSnapshot('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1');
        $location = new Location(Uuid::v7(), 'owner', $address, new \DateTimeImmutable());
        $invalid = LocationSnapshot::fromArray([...$location->snapshot()->jsonSerialize(), 'enterprise' => str_repeat('Я', 256)]);

        $this->expectException(AppException::class);
        $location->change($invalid, new \DateTimeImmutable());
    }

    public function test_street_type_survives_creation_and_editing(): void
    {
        $city = new Settlement('Москва', SettlementType::City);
        $location = new Location(Uuid::v7(), 'owner', new LocationSnapshot('Россия', $city, 'Лесная', '1', 'Склад', 0.0, 0.0, streetType: StreetType::Street), new \DateTimeImmutable());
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
        $location = new Location($id, 'owner', new LocationSnapshot('Россия', new Settlement('Екаетринбург', SettlementType::City), 'Ленина', '1', 'Склад', 56.8, 60.6), $createdAt);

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

    public function test_rejects_blank_owner(): void
    {
        $this->expectException(AppException::class);
        new Location(Uuid::v7(), ' ', new LocationSnapshot('Россия', new Settlement('База', SettlementType::City), 'Ленина', '1'), new \DateTimeImmutable());
    }
}
