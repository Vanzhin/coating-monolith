<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\DriverProfile;

use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class DriverProfileTest extends TestCase
{
    public function test_driver_profile_contains_details_and_route_settings(): void
    {
        $id = Uuid::v7();
        $details = $this->details();
        $base = $this->location('База');
        $destination = new Destination($this->location('Точка А'), 14);
        $profile = new DriverProfile($id, 'owner', $details, $base, $destination);

        self::assertSame((string) $id, $profile->getId());
        self::assertSame('owner', $profile->getOwnerId());
        self::assertTrue($profile->isOwnedBy('owner'));
        self::assertFalse($profile->isOwnedBy('another'));
        self::assertSame($details, $profile->getDriverDetails());
        self::assertTrue($base->hasSameSnapshot($profile->getBase()));
        self::assertEquals([$destination], $profile->getDestinations());
    }

    public function test_rejects_empty_owner(): void
    {
        $this->expectException(AppException::class);
        new DriverProfile(Uuid::v7(), ' ', $this->details(), $this->location('База'));
    }

    public function test_destination_cannot_be_the_base(): void
    {
        $profile = $this->profile();
        $this->expectException(AppException::class);
        $profile->replaceDestinations(new Destination($this->location('База'), 1));
    }

    public function test_changing_base_to_a_destination_is_rejected_without_mutation(): void
    {
        $profile = $this->profile();
        $destination = new Destination($this->location('Точка А'), 14);
        $profile->replaceDestinations($destination);
        $storedDestinations = $profile->getDestinations();

        try {
            $profile->changeBase($this->location('Точка А'));
            self::fail('База не должна совпадать с направлением.');
        } catch (AppException) {
            self::assertSame('База', $profile->getBase()->city?->name);
            self::assertSame($storedDestinations, $profile->getDestinations());
        }
    }

    public function test_existing_locations_become_references_but_new_location_is_preserved(): void
    {
        $baseId = Uuid::v7();
        $destinationId = Uuid::v7();
        $base = $this->location('База')->withId($baseId);
        $existing = $this->location('Существующая')->withId($destinationId);
        $new = $this->location('Новая');
        $route = DriverProfile::routeWithLocationReferences(new RouteSettings($base, new Destination($existing, 10), new Destination($new, 20)));

        self::assertTrue($route->base->isReference());
        self::assertTrue($baseId->equals($route->base->id));
        self::assertTrue($route->destinations()[0]->location->isReference());
        self::assertTrue($destinationId->equals($route->destinations()[0]->location->id));
        self::assertSame($new, $route->destinations()[1]->location);
        self::assertSame(20, $route->destinations()[1]->distance);
    }

    private function profile(): DriverProfile
    {
        return new DriverProfile(Uuid::v7(), 'owner', $this->details(), $this->location('База'));
    }

    private function location(string $name): Location
    {
        return new Location('Россия', new Settlement($name, SettlementType::City), 'Ленина', '1');
    }

    private function details(): DriverDetails
    {
        return new DriverDetails(FullName::of('Иванов', 'Иван'), '00 00 000000', new \DateTimeImmutable('2020-01-01'), '000-000-000 00');
    }
}
