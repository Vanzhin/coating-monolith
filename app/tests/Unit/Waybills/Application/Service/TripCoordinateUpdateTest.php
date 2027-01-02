<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\Service;

use App\Shared\Application\Security\AccessGuard;
use App\Shared\Application\Security\AuthChecker;
use App\Shared\Domain\Security\AuthUserFetcherInterface;
use App\Tests\Support\WaybillDriverFixture;
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Uid\Uuid;

final class TripCoordinateUpdateTest extends TestCase
{
    public function test_preview_uses_current_coordinates_for_repeated_references_without_writing(): void
    {
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: 55.7, longitude: 37.6), new \DateTimeImmutable());
        $reference = Location::reference($entry->snapshot()->id);
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $catalog = $this->catalog($repository);
        $trip = new TripInput(null, new \DateTimeImmutable('2026-01-01'), new Destination($reference, 1));

        $result = $catalog->restoreTripCoordinates(null, new RouteSettings($reference), null, $trip, $trip);

        self::assertCount(2, $result);
        foreach ($result as $item) {
            self::assertSame(55.7, $item->destination->location->latitude);
            self::assertSame(37.6, $item->destination->location->longitude);
            self::assertSame($entry->getId(), (string) $item->destination->location->id);
        }
    }

    public function test_preview_preserves_manual_zero_coordinates_without_writing(): void
    {
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->expects(self::never())->method('add');
        $location = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: 0.0, longitude: 0.0);
        $trip = new TripInput(null, new \DateTimeImmutable('2026-01-01'), new Destination($location, 1));

        $result = $this->catalog($repository)->restoreTripCoordinates(null, null, null, $trip);

        self::assertSame(0.0, $result[0]->destination->location->latitude);
        self::assertSame(0.0, $result[0]->destination->location->longitude);
    }

    public function test_preview_uses_foreign_full_address_with_id(): void
    {
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('another-owner'), new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: 55.7, longitude: 37.6), new \DateTimeImmutable());
        $address = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', id: $entry->snapshot()->id);
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $trip = new TripInput(null, new \DateTimeImmutable('2026-01-01'), new Destination($address, 1));

        $result = $this->catalog($repository)->restoreTripCoordinates(null, null, null, $trip);

        self::assertSame(55.7, $result[0]->destination->location->latitude);
        self::assertSame(37.6, $result[0]->destination->location->longitude);
    }

    public function test_preview_keeps_full_address_from_linked_route_settings(): void
    {
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('another-owner'), new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: 55.7, longitude: 37.6), new \DateTimeImmutable());
        $address = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', id: $entry->snapshot()->id);
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $trip = new TripInput(null, new \DateTimeImmutable('2026-01-01'), new Destination($address, 1));

        $result = $this->catalog($repository)->restoreTripCoordinates(null, new RouteSettings($entry->snapshot()), null, $trip);

        self::assertSame(55.7, $result[0]->destination->location->latitude);
        self::assertSame(37.6, $result[0]->destination->location->longitude);
    }

    private function catalog(LocationRepositoryInterface $repository): LocationCatalog
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $user = $this->createStub(AuthUserFetcherInterface::class);
        $signer = $this->createStub(LocationSnapshotSigner::class);

        return new LocationCatalog($repository, new LocationAccessControl(new AccessGuard(new AuthChecker($checker)), $user), $signer, $this->createStub(DriverProfileRepositoryInterface::class));
    }
}
