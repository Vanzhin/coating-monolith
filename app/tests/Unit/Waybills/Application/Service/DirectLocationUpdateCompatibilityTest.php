<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\Service;

use App\Shared\Application\Security\AccessGuard;
use App\Shared\Application\Security\AuthChecker;
use App\Shared\Domain\Security\AuthUserFetcherInterface;
use App\Tests\Support\WaybillDriverFixture;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Application\UseCase\Command\UpdateLocation\UpdateLocationCommand;
use App\Waybills\Application\UseCase\Command\UpdateLocation\UpdateLocationCommandHandler;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Route\StreetType;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Uid\Uuid;

final class DirectLocationUpdateCompatibilityTest extends TestCase
{
    public function test_direct_commands_preserve_omitted_coordinates_and_honor_explicit_clearing(): void
    {
        $id = Uuid::v7();
        $city = new Settlement('Москва', SettlementType::City);
        $entry = new CatalogLocation($id, WaybillDriverFixture::forOwner('owner'), new Location('Россия', $city, 'Лесная', '1', enterprise: 'Склад', latitude: 55.0, longitude: 37.0, streetType: StreetType::Street), new \DateTimeImmutable());
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->method('transactional')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $repository->expects(self::exactly(3))->method('add');
        $signer = $this->createStub(LocationSnapshotSigner::class);
        $signer->method('verify')->willReturnCallback(static fn (): array => [$entry->getId() => $entry->snapshot()->snapshotHash()]);
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn(false);
        $user = $this->createStub(AuthUserFetcherInterface::class);
        $user->method('getAuthUserId')->willReturn('owner');
        $catalog = new LocationCatalog($repository, new LocationAccessControl(new AccessGuard(new AuthChecker($checker)), $user), $signer, $this->createStub(DriverProfileRepositoryInterface::class));
        $handler = new UpdateLocationCommandHandler($repository, $catalog);

        $original = $entry->snapshot();
        $result = $handler(new UpdateLocationCommand($id, new Location('Россия', $city, 'Лесная', '1', streetType: StreetType::Lane), 'proof'));
        self::assertSame($original->snapshotHash(), $result->before?->snapshotHash());
        self::assertSame($entry->snapshot()->snapshotHash(), $result->location->snapshotHash());
        $first = $result->location;
        self::assertSame(StreetType::Lane, $first->streetType);
        self::assertSame(55.0, $first->latitude);
        self::assertSame(37.0, $first->longitude);
        self::assertSame('Склад', $first->enterprise);

        $second = $handler(new UpdateLocationCommand($id, new Location('Россия', $city, 'Лесная', '1', enterprise: null, latitude: null, longitude: null, streetType: StreetType::Lane), 'proof'))->location;
        self::assertNull($second->latitude);
        self::assertNull($second->longitude);
        self::assertNull($second->enterprise);

        $partial = (new LocationFormMapper())->fromArray(['house' => '2']);
        $third = $handler(new UpdateLocationCommand($id, $partial, 'proof'))->location;
        self::assertSame('2', $third->house);
        self::assertSame('Москва', $third->city?->name);
        self::assertSame('Лесная', $third->street);
        self::assertSame(StreetType::Lane, $third->streetType);
    }
}
