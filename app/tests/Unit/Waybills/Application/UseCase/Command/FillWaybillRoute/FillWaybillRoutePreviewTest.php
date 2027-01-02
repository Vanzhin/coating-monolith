<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\UseCase\Command\FillWaybillRoute;

use App\Shared\Application\Security\AccessGuard;
use App\Shared\Application\Security\AuthChecker;
use App\Shared\Domain\Security\AuthUserFetcherInterface;
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class FillWaybillRoutePreviewTest extends TestCase
{
    public function test_preview_keeps_new_manual_address_and_coordinates_without_writing(): void
    {
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->expects(self::never())->method('add');
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $user = $this->createStub(AuthUserFetcherInterface::class);
        $signer = $this->createStub(LocationSnapshotSigner::class);
        $catalog = new LocationCatalog($repository, new LocationAccessControl(new AccessGuard(new AuthChecker($checker)), $user), $signer, $this->createStub(DriverProfileRepositoryInterface::class));
        $address = new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: 0.0, longitude: 0.0);
        $trip = new TripInput(null, new \DateTimeImmutable('2026-01-10'), new Destination($address, 10));

        $result = $catalog->restoreTripCoordinates(null, null, null, $trip);

        self::assertSame($address, $result[0]->destination->location);
        self::assertSame(0.0, $result[0]->destination->location->latitude);
        self::assertSame(0.0, $result[0]->destination->location->longitude);
        self::assertSame(10, $result[0]->destination->distance);
    }
}
