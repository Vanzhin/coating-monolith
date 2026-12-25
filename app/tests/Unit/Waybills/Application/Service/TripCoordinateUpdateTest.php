<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\Service;

use App\Shared\Application\Security\AccessGuard;
use App\Shared\Application\Security\AuthChecker;
use App\Shared\Domain\Security\AuthUserFetcherInterface;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationSnapshotConflictException;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Uid\Uuid;

final class TripCoordinateUpdateTest extends TestCase
{
    public function test_one_edit_updates_the_shared_point_once_and_preserves_its_id(): void
    {
        $entry = $this->entry();
        $before = $entry->snapshot();
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::once())->method('add')->with($entry);
        $catalog = $this->catalog($repository, [$entry->getId() => $before->snapshotHash()]);
        $edited = $this->withCoordinates($before, 0.0, 0.0);

        $updates = $catalog->updateTripCoordinates($this->trip($before), $this->trip($edited));

        self::assertSame($entry->getId(), (string) $entry->snapshot()->id);
        self::assertSame(0.0, $entry->snapshot()->latitude);
        self::assertSame(0.0, $entry->snapshot()->longitude);
        self::assertSame(['before' => $before->snapshotHash(), 'after' => $entry->snapshot()->snapshotHash()], $updates[$entry->getId()]);
    }

    public function test_clearing_coordinates_updates_the_existing_point(): void
    {
        $entry = $this->entry();
        $before = $entry->snapshot();
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::once())->method('add')->with($entry);

        $this->catalog($repository, [$entry->getId() => $before->snapshotHash()])
            ->updateTripCoordinates($this->trip($this->withCoordinates($before, null, null)));

        self::assertNull($entry->snapshot()->latitude);
        self::assertNull($entry->snapshot()->longitude);
    }

    public function test_different_edits_of_the_same_point_are_rejected(): void
    {
        $entry = $this->entry();
        $before = $entry->snapshot();
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $catalog = $this->catalog($repository, [$entry->getId() => $before->snapshotHash()]);

        $this->expectException(LocationSnapshotConflictException::class);
        $catalog->updateTripCoordinates($this->trip($this->withCoordinates($before, 1.0, 2.0)), $this->trip($this->withCoordinates($before, 3.0, 4.0)));
    }

    public function test_stale_proof_cannot_change_coordinates(): void
    {
        $entry = $this->entry();
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $catalog = $this->catalog($repository, [$entry->getId() => str_repeat('0', 64)]);

        $this->expectException(LocationSnapshotConflictException::class);
        $catalog->updateTripCoordinates($this->trip($this->withCoordinates($entry->snapshot(), 1.0, 2.0)));
    }

    public function test_foreign_point_cannot_be_edited(): void
    {
        $entry = $this->entry('another-owner');
        $before = $entry->snapshot();
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $catalog = $this->catalog($repository, [$entry->getId() => $before->snapshotHash()]);

        $this->expectException(ForbiddenException::class);
        $catalog->updateTripCoordinates($this->trip($this->withCoordinates($before, 1.0, 2.0)));
    }

    public function test_unchanged_foreign_reference_does_not_require_edit_access(): void
    {
        $entry = $this->entry('another-owner');
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');

        $snapshot = $entry->snapshot();
        $trip = new TripInput(null, new \DateTimeImmutable('2026-01-01'), new Destination(Location::reference($snapshot->id), 1), coordinateUpdate: $snapshot);
        self::assertSame([], $this->catalog($repository, [])->updateTripCoordinates($trip));
    }

    public function test_missing_proof_cannot_change_coordinates(): void
    {
        $entry = $this->entry();
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $coordinates = $this->withCoordinates($entry->snapshot(), 1.0, 2.0);
        $trip = new TripInput(null, new \DateTimeImmutable('2026-01-01'), new Destination(Location::reference($coordinates->id), 1), coordinateUpdate: $coordinates);

        $this->expectException(LocationSnapshotConflictException::class);
        $this->catalog($repository, [])->updateTripCoordinates($trip);
    }

    public function test_unchanged_original_coordinates_do_not_overwrite_a_concurrent_change(): void
    {
        $entry = $this->entry();
        $original = $entry->snapshot();
        $entry->change($this->withCoordinates($original, 1.0, 2.0), new \DateTimeImmutable());
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $trip = new TripInput(null, new \DateTimeImmutable('2026-01-01'), new Destination(Location::reference($original->id), 1), coordinateUpdate: $original, locationProof: 'proof', coordinateOriginal: $original);

        self::assertSame([], $this->catalog($repository, [$entry->getId() => $original->snapshotHash()])->updateTripCoordinates($trip));
        self::assertSame(1.0, $entry->snapshot()->latitude);
    }

    public function test_original_snapshot_cannot_be_forged_to_hide_an_edit(): void
    {
        $entry = $this->entry();
        $original = $entry->snapshot();
        $forged = $this->withCoordinates($original, 1.0, 2.0);
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $trip = new TripInput(null, new \DateTimeImmutable('2026-01-01'), new Destination(Location::reference($original->id), 1), coordinateUpdate: $forged, locationProof: 'proof', coordinateOriginal: $forged);

        $this->expectException(LocationSnapshotConflictException::class);
        $this->catalog($repository, [$entry->getId() => $original->snapshotHash()])->updateTripCoordinates($trip);
    }

    public function test_concurrent_identical_coordinates_do_not_validate_a_stale_snapshot(): void
    {
        $entry = $this->entry();
        $original = $entry->snapshot();
        $edited = $this->withCoordinates($original, 1.0, 2.0);
        $entry->change($edited, new \DateTimeImmutable());
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $trip = new TripInput(null, new \DateTimeImmutable('2026-01-01'), new Destination(Location::reference($original->id), 1), coordinateUpdate: $edited, locationProof: 'proof', coordinateOriginal: $original);

        $this->expectException(LocationSnapshotConflictException::class);
        $this->catalog($repository, [$entry->getId() => $original->snapshotHash()])->updateTripCoordinates($trip);
    }

    public function test_omitted_original_does_not_make_stale_proof_valid_when_coordinates_match(): void
    {
        $entry = $this->entry();
        $original = $entry->snapshot();
        $concurrent = Location::fromArray([...$original->jsonSerialize(), 'street' => 'Новая', 'latitude' => 1.0, 'longitude' => 2.0]);
        $entry->change($concurrent, new \DateTimeImmutable());
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $trip = $this->trip($this->withCoordinates($original, 1.0, 2.0));

        $this->expectException(LocationSnapshotConflictException::class);
        $this->catalog($repository, [$entry->getId() => $original->snapshotHash()])->updateTripCoordinates($trip);
    }

    public function test_unchanged_legacy_coordinates_without_proof_remain_readable(): void
    {
        $entry = $this->entry();
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $snapshot = $entry->snapshot();
        $trip = new TripInput(null, new \DateTimeImmutable('2026-01-01'), new Destination(Location::reference($snapshot->id), 1), coordinateUpdate: $snapshot);

        self::assertSame([], $this->catalog($repository, [])->updateTripCoordinates($trip));
    }

    public function test_conflicting_proof_on_unchanged_duplicate_is_not_ignored(): void
    {
        $entry = $this->entry();
        $original = $entry->snapshot();
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn(false);
        $user = $this->createStub(AuthUserFetcherInterface::class);
        $user->method('getAuthUserId')->willReturn('owner');
        $signer = $this->createStub(LocationSnapshotSigner::class);
        $signer->method('verify')->willReturnCallback(static fn (string $context, string $proof): array => [
            $entry->getId() => 'old' === $proof ? str_repeat('0', 64) : $original->snapshotHash(),
        ]);
        $catalog = new LocationCatalog($repository, new LocationAccessControl(new AccessGuard(new AuthChecker($checker)), $user), $signer);
        $unchanged = new TripInput(null, new \DateTimeImmutable('2026-01-01'), new Destination(Location::reference($original->id), 1), locationProof: 'old');
        $edited = new TripInput(null, new \DateTimeImmutable('2026-01-01'), new Destination(Location::reference($original->id), 1), coordinateUpdate: $this->withCoordinates($original, 1.0, 2.0), locationProof: 'new');

        $this->expectException(LocationSnapshotConflictException::class);
        $catalog->updateTripCoordinates($unchanged, $edited);
    }

    public function test_a_coordinate_edit_cannot_target_a_different_reference(): void
    {
        $entry = $this->entry();
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->expects(self::never())->method('findOneById');
        $repository->expects(self::never())->method('add');
        $coordinates = $this->withCoordinates($entry->snapshot(), 1.0, 2.0);
        $trip = new TripInput(null, new \DateTimeImmutable('2026-01-01'), new Destination(Location::reference(Uuid::v7()), 1), coordinateUpdate: $coordinates, locationProof: 'proof');

        $this->expectException(\App\Shared\Infrastructure\Exception\AppException::class);
        $this->catalog($repository, [])->updateTripCoordinates($trip);
    }

    private function entry(string $owner = 'owner'): CatalogLocation
    {
        return new CatalogLocation(Uuid::v7(), $owner, new Location('Россия', new Settlement('Москва', SettlementType::City), 'Лесная', '1', latitude: 55.7, longitude: 37.6), new \DateTimeImmutable());
    }

    private function withCoordinates(Location $location, ?float $latitude, ?float $longitude): Location
    {
        return Location::fromArray([...$location->jsonSerialize(), 'latitude' => $latitude, 'longitude' => $longitude]);
    }

    private function trip(Location $coordinates): TripInput
    {
        return new TripInput(null, new \DateTimeImmutable('2026-01-01'), new Destination(Location::reference($coordinates->id), 1), coordinateUpdate: $coordinates, locationProof: 'proof');
    }

    /** @param array<string, string> $seen */
    private function catalog(LocationRepositoryInterface $repository, array $seen): LocationCatalog
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn(false);
        $user = $this->createStub(AuthUserFetcherInterface::class);
        $user->method('getAuthUserId')->willReturn('owner');
        $signer = $this->createStub(LocationSnapshotSigner::class);
        $signer->method('verify')->willReturn($seen);

        return new LocationCatalog($repository, new LocationAccessControl(new AccessGuard(new AuthChecker($checker)), $user), $signer);
    }
}
