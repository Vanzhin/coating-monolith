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
use App\Waybills\Domain\Aggregate\Route\DestinationSelectionOutdatedException;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class DriverProfileTest extends TestCase
{
    public function test_profile_can_be_created_without_base_and_destinations(): void
    {
        $id = Uuid::v7();
        $details = $this->details();
        $profile = new DriverProfile($id, 'owner', $details);

        self::assertSame((string) $id, $profile->getId());
        self::assertSame('owner', $profile->getOwnerId());
        self::assertTrue($profile->isOwnedBy('owner'));
        self::assertFalse($profile->isOwnedBy('another'));
        self::assertSame($details, $profile->getDriverDetails());
        self::assertNull($profile->getBase());
        self::assertSame([], $profile->getDestinations());
    }

    public function test_rejects_empty_owner(): void
    {
        $this->expectException(AppException::class);
        new DriverProfile(Uuid::v7(), ' ', $this->details());
    }

    public function test_destinations_can_be_added_before_base(): void
    {
        $profile = $this->profile();
        $destination = $this->location($profile, 'Точка А');
        $profile->addDestination($destination, new PositiveNumber(14));

        self::assertNull($profile->getBase());
        self::assertSame(14, $profile->getDestinations()[0]->distance);
        $profile->changeBase($this->location($profile, 'База'));
        self::assertSame('База', $profile->getBase()?->city?->name);
        self::assertSame('Точка А', $profile->getDestinations()[0]->location->city?->name);
    }

    public function test_destination_cannot_be_base(): void
    {
        $profile = $this->profile();
        $base = $this->location($profile, 'База');
        $profile->changeBase($base);

        $this->expectException(AppException::class);
        $profile->addDestination($base, new PositiveNumber(1));
    }

    public function test_changing_base_to_a_destination_is_rejected_without_mutation(): void
    {
        $profile = $this->profile();
        $base = $this->location($profile, 'База');
        $destination = $this->location($profile, 'Точка А');
        $profile->changeBase($base);
        $profile->addDestination($destination, new PositiveNumber(14));

        try {
            $profile->changeBase($destination);
            self::fail('База не должна совпадать с направлением.');
        } catch (AppException) {
            self::assertSame('База', $profile->getBase()?->city?->name);
            self::assertSame(14, $profile->getDestinations()[0]->distance);
        }
    }

    public function test_another_profiles_location_cannot_be_used(): void
    {
        $profile = $this->profile();
        $foreign = $this->location($this->profile('other'), 'Другая');

        try {
            $profile->changeBase($foreign);
            self::fail('Чужой адрес не должен стать базой.');
        } catch (AppException) {
            self::assertNull($profile->getBase());
        }
        $this->expectException(AppException::class);
        $profile->addDestination($foreign, new PositiveNumber(10));
    }

    public function test_destination_can_be_changed_and_removed_by_location_id(): void
    {
        $profile = $this->profile();
        $first = $this->location($profile, 'Первая');
        $second = $this->location($profile, 'Вторая');
        $profile->addDestination($first, new PositiveNumber(10));
        $profile->changeDestination(Uuid::fromString($first->getId()), $second, new PositiveNumber(20));

        self::assertSame('Вторая', $profile->getDestinations()[0]->location->city?->name);
        self::assertSame(20, $profile->getDestinations()[0]->distance);
        self::assertSame(0, $profile->removeDestination(Uuid::fromString($second->getId())));
        self::assertSame([], $profile->getDestinations());
    }

    public function test_destination_cannot_be_changed_to_another_profiles_location(): void
    {
        $profile = $this->profile();
        $own = $this->location($profile, 'Своя');
        $foreignProfile = $this->profile('other');
        $foreign = $this->location($foreignProfile, 'Чужая');
        $profile->addDestination($own, new PositiveNumber(10));

        try {
            $profile->changeDestination(Uuid::fromString($own->getId()), $foreign, new PositiveNumber(20));
            self::fail('Нельзя заменить направление чужим адресом.');
        } catch (AppException) {
            self::assertSame('Своя', $profile->getDestinations()[0]->location->city?->name);
            self::assertSame(10, $profile->getDestinations()[0]->distance);
            self::assertSame([], $foreignProfile->getDestinations());
        }
    }

    public function test_ambiguous_legacy_destination_is_not_changed(): void
    {
        $profile = $this->profile();
        $location = $this->location($profile, 'Точка');
        $records = new ArrayCollection([
            new DriverDestination(Uuid::v7(), $location, new PositiveNumber(10)),
            new DriverDestination(Uuid::v7(), $location, new PositiveNumber(20)),
        ]);
        (new \ReflectionProperty($location, 'destinations'))->setValue($location, $records);

        try {
            $profile->removeDestination(Uuid::fromString($location->getId()));
            self::fail('Неоднозначное направление нельзя удалить.');
        } catch (DestinationSelectionOutdatedException) {
            self::assertCount(2, $profile->getDestinations());
        }
    }

    private function profile(string $owner = 'owner'): DriverProfile
    {
        return new DriverProfile(Uuid::v7(), $owner, $this->details());
    }

    private function location(DriverProfile $profile, string $name): CatalogLocation
    {
        $address = new Location('Россия', new Settlement($name, SettlementType::City), 'Ленина', '1');

        return new CatalogLocation(Uuid::v7(), $profile, $address, new \DateTimeImmutable());
    }

    private function details(): DriverDetails
    {
        return new DriverDetails(FullName::of('Иванов', 'Иван'), '00 00 000000', new \DateTimeImmutable('2020-01-01'), '000-000-000 00');
    }
}
