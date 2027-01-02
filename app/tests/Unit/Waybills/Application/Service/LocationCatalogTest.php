<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\Service;

use App\Shared\Application\Security\AccessGuard;
use App\Shared\Application\Security\AuthChecker;
use App\Shared\Domain\Repository\PaginationResult;
use App\Shared\Domain\Security\AuthUserFetcherInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Tests\Support\WaybillDriverFixture;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationSnapshotConflictException;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Domain\Aggregate\Route\StreetType;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Uid\Uuid;

final class LocationCatalogTest extends TestCase
{
    public function test_unchanged_legacy_address_without_id_does_not_create_a_binding(): void
    {
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->expects(self::never())->method('findByFilter');
        $repository->expects(self::never())->method('add');
        $old = Location::fromArray(['country' => 'Россия', 'city' => 'Москва', 'street' => 'вцкуа34а', 'house' => '']);
        $settings = new RouteSettings($old);

        $result = $this->catalog($repository)->synchronizeSettings($settings, $settings);

        self::assertSame($old->jsonSerialize(), $result->base->jsonSerialize());
    }

    public function test_new_incomplete_address_is_rejected_before_matching(): void
    {
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->expects(self::never())->method('findByFilter');
        $address = Location::fromArray(['country' => 'Россия', 'city' => null, 'street' => '', 'house' => '']);

        $this->expectException(AppException::class);
        $this->catalog($repository)->resolve($address);
    }

    public function test_changed_legacy_address_is_rejected_before_matching(): void
    {
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->expects(self::never())->method('findByFilter');
        $old = Location::fromArray(['country' => 'Россия', 'city' => 'Москва', 'street' => '', 'house' => '']);
        $changed = Location::fromArray(['country' => 'Россия', 'city' => 'Москва', 'street' => '', 'house' => '2']);

        $this->expectException(AppException::class);
        $this->catalog($repository)->synchronizeSettings(new RouteSettings($changed), new RouteSettings($old));
    }

    public function test_valid_address_is_matched_without_creating_a_duplicate(): void
    {
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $address = $this->validAddress();
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $address, new \DateTimeImmutable());
        $repository->method('findByFilter')->willReturn(new PaginationResult([$entry], 1));
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');

        self::assertSame($entry->getId(), (string) $this->catalog($repository)->resolve($address)->id);
    }

    public function test_address_preparation_uses_virtual_coordinates_but_keeps_database_snapshot(): void
    {
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $this->validAddress(), new \DateTimeImmutable());
        $before = $entry->snapshot();
        $after = Location::fromArray([...$before->jsonSerialize(), 'latitude' => 0.0, 'longitude' => 0.0]);
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findByFilter')->willReturn(new PaginationResult([$entry], 1));
        $repository->expects(self::never())->method('add');
        $catalog = $this->catalog($repository);
        $address = $after->withId(null);

        [$prepared, $selected, $baseline] = $catalog->planAddress($address, true, [$entry->getId() => $after]);

        self::assertTrue($prepared->hasSameCoordinates($after));
        self::assertSame($entry->getId(), (string) $selected->id);
        self::assertSame(0.0, $selected->latitude);
        self::assertSame($before->snapshotHash(), $baseline->snapshotHash());
        self::assertNull($entry->snapshot()->latitude);
    }

    public function test_address_preparation_reuses_a_planned_new_point_without_writing(): void
    {
        $address = $this->validAddress();
        $planned = $address->withId(Uuid::v7());
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findByFilter')->willReturn(new PaginationResult([], 0));
        $repository->expects(self::never())->method('add');
        $catalog = $this->catalog($repository);

        [, $selected, $baseline] = $catalog->planAddress($address, true, [], [$planned]);

        self::assertTrue($selected->hasSameSnapshot($planned));
        self::assertNull($baseline);
    }

    public function test_address_preparation_does_not_infer_ambiguous_coordinates_including_planned_points(): void
    {
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $this->validAddress(), new \DateTimeImmutable());
        $planned = Location::fromArray([...$this->validAddress()->jsonSerialize(), 'id' => (string) Uuid::v7(), 'latitude' => 1.0, 'longitude' => 2.0]);
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findByFilter')->willReturn(new PaginationResult([$entry], 1));
        $repository->expects(self::never())->method('add');
        $catalog = $this->catalog($repository);

        [, $selected] = $catalog->planAddress($this->validAddress(), true, [], [$planned]);

        self::assertNull($selected);
    }

    public function test_exact_resolution_distinguishes_street_types(): void
    {
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $base = $this->validAddress()->jsonSerialize();
        $street = Location::fromArray([...$base, 'streetType' => StreetType::Street->value]);
        $avenue = Location::fromArray([...$base, 'streetType' => StreetType::Avenue->value]);
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $street, new \DateTimeImmutable());
        $repository->method('findByFilter')->willReturn(new PaginationResult([$entry], 1));
        $repository->expects(self::once())->method('add')->with(self::callback(static fn (CatalogLocation $location): bool => StreetType::Avenue === $location->snapshot()->streetType));

        $result = $this->catalog($repository)->resolveExact($avenue);
        self::assertNotSame($entry->getId(), (string) $result->id);
        self::assertSame(StreetType::Avenue, $result->streetType);
    }

    public function test_linked_legacy_reference_survives_but_new_selection_is_rejected(): void
    {
        $entry = $this->legacyEntry();
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $reference = Location::reference(Uuid::fromString($entry->getId()));
        $catalog = $this->catalog($repository);
        $old = new RouteSettings($entry->snapshot());

        self::assertSame($entry->snapshot()->jsonSerialize(), $catalog->synchronizeSettings(new RouteSettings($reference), $old)->base->jsonSerialize());

        $this->expectException(AppException::class);
        $catalog->actualizeForSelection(Uuid::fromString($entry->getId()));
    }

    public function test_stale_selection_still_reports_conflict_before_validation(): void
    {
        $entry = $this->legacyEntry();
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $current = $entry->snapshot();
        $edited = Location::fromArray([...$current->jsonSerialize(), 'house' => '2']);

        $this->expectException(LocationSnapshotConflictException::class);
        $this->catalog($repository)->synchronizeSettings(new RouteSettings($edited), new RouteSettings($current), [$entry->getId() => str_repeat('0', 64)]);
    }

    public function test_confirmed_change_to_linked_legacy_address_must_be_complete(): void
    {
        $entry = $this->legacyEntry();
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $current = $entry->snapshot();
        $edited = Location::fromArray([...$current->jsonSerialize(), 'house' => '2']);

        $this->expectException(AppException::class);
        $this->catalog($repository)->synchronizeSettings(new RouteSettings($edited), new RouteSettings($current), [$entry->getId() => $current->snapshotHash()]);
    }

    public function test_coordinates_are_updated_in_place_and_can_be_cleared(): void
    {
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $this->validAddress(), new \DateTimeImmutable());
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::exactly(2))->method('add')->with($entry);
        $catalog = $this->catalog($repository);
        $original = $entry->snapshot();
        $zero = Location::fromArray([...$original->jsonSerialize(), 'latitude' => 0.0, 'longitude' => 0.0]);

        $updated = $catalog->synchronizeSettings(new RouteSettings($zero), new RouteSettings($original), [$entry->getId() => $original->snapshotHash()])->base;
        self::assertSame($entry->getId(), (string) $updated->id);
        self::assertSame(0.0, $updated->latitude);
        self::assertSame(0.0, $updated->longitude);

        $cleared = Location::fromArray([...$updated->jsonSerialize(), 'latitude' => null, 'longitude' => null]);
        $result = $catalog->synchronizeSettings(new RouteSettings($cleared), new RouteSettings($updated), [$entry->getId() => $updated->snapshotHash()])->base;
        self::assertSame($entry->getId(), (string) $result->id);
        self::assertNull($result->latitude);
        self::assertNull($result->longitude);
    }

    public function test_shared_update_locks_and_rejects_stale_proof(): void
    {
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $this->validAddress(), new \DateTimeImmutable());
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->expects(self::once())->method('findOneById')->with($entry->getId(), true)->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $address = Location::fromArray([...$entry->snapshot()->jsonSerialize(), 'latitude' => 1.0, 'longitude' => 2.0]);

        $this->expectException(LocationSnapshotConflictException::class);
        $this->catalog($repository)->updateExisting($address, [$entry->getId() => str_repeat('0', 64)]);
    }

    public function test_shared_update_restores_omitted_fields_from_locked_entry_even_when_address_changes(): void
    {
        $address = Location::fromArray([...$this->validAddress()->jsonSerialize(), 'streetType' => 'lane', 'latitude' => 55.0, 'longitude' => 37.0]);
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $address, new \DateTimeImmutable());
        $current = $entry->snapshot();
        $data = $current->jsonSerialize();
        unset($data['streetType'], $data['latitude'], $data['longitude']);
        $data['house'] = '10';
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->expects(self::once())->method('findOneById')->with($entry->getId(), true)->willReturn($entry);
        $repository->expects(self::once())->method('add');

        $result = $this->catalog($repository)->updateExisting(Location::fromArray($data), [$entry->getId() => $current->snapshotHash()]);

        self::assertSame('10', $result->house);
        self::assertSame(StreetType::Lane, $result->streetType);
        self::assertSame(55.0, $result->latitude);
        self::assertSame(37.0, $result->longitude);
    }

    public function test_old_profile_form_does_not_clear_omitted_fields(): void
    {
        $address = Location::fromArray([...$this->validAddress()->jsonSerialize(), 'streetType' => 'lane', 'latitude' => 55.0, 'longitude' => 37.0]);
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $address, new \DateTimeImmutable());
        $current = $entry->snapshot();
        $data = $current->jsonSerialize();
        unset($data['streetType'], $data['latitude'], $data['longitude']);
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');

        $result = $this->catalog($repository)->synchronizeSettings(new RouteSettings(Location::fromArray($data)), new RouteSettings($current), baseCoordinatesProvided: false)->base;
        self::assertTrue($current->hasSameSnapshot($result));
    }

    public function test_shared_update_explicitly_clears_street_type_and_coordinates(): void
    {
        $address = Location::fromArray([...$this->validAddress()->jsonSerialize(), 'streetType' => 'lane', 'latitude' => 55.0, 'longitude' => 37.0]);
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $address, new \DateTimeImmutable());
        $current = $entry->snapshot();
        $edited = Location::fromArray([...$current->jsonSerialize(), 'streetType' => null, 'latitude' => null, 'longitude' => null]);
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::once())->method('add');

        $result = $this->catalog($repository)->updateExisting($edited, [$entry->getId() => $current->snapshotHash()]);
        self::assertNull($result->streetType);
        self::assertNull($result->latitude);
        self::assertNull($result->longitude);
    }

    public function test_shared_update_rejects_another_owners_location(): void
    {
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('another-owner'), $this->validAddress(), new \DateTimeImmutable());
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $original = $entry->snapshot();
        $address = Location::fromArray([...$original->jsonSerialize(), 'latitude' => 1.0, 'longitude' => 2.0]);

        $this->expectException(ForbiddenException::class);
        $this->catalog($repository)->updateExisting($address, [$entry->getId() => $original->snapshotHash()]);
    }

    public function test_profile_coordinate_change_requires_proof(): void
    {
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $this->validAddress(), new \DateTimeImmutable());
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $original = $entry->snapshot();
        $edited = Location::fromArray([...$original->jsonSerialize(), 'latitude' => 1.0, 'longitude' => 2.0]);

        $this->expectException(LocationSnapshotConflictException::class);
        $this->catalog($repository)->synchronizeSettings(new RouteSettings($edited), new RouteSettings($original));
    }

    public function test_linked_foreign_location_coordinates_cannot_be_edited(): void
    {
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('another-owner'), $this->validAddress(), new \DateTimeImmutable());
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $original = $entry->snapshot();
        $edited = Location::fromArray([...$original->jsonSerialize(), 'latitude' => 1.0, 'longitude' => 2.0]);

        $this->expectException(ForbiddenException::class);
        $this->catalog($repository)->synchronizeSettings(new RouteSettings($edited), new RouteSettings($original), [$entry->getId() => $original->snapshotHash()]);
    }

    public function test_repeated_identical_location_changes_are_applied_once(): void
    {
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $this->validAddress(), new \DateTimeImmutable());
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::once())->method('add');
        $original = $entry->snapshot();
        $edited = Location::fromArray([...$original->jsonSerialize(), 'latitude' => 1.0, 'longitude' => 2.0]);
        $base = Location::fromArray([...$this->validAddress()->jsonSerialize(), 'house' => '5']);
        $settings = new RouteSettings($base, new Destination($edited, 1), new Destination($edited, 2));
        $previous = new RouteSettings($base, new Destination($original, 1), new Destination($original, 2));

        $result = $this->catalog($repository)->synchronizeSettings($settings, $previous, [$entry->getId() => $original->snapshotHash()]);
        self::assertSame($entry->getId(), (string) $result->destinations()[0]->location->id);
        self::assertSame(1.0, $result->destinations()[1]->location->latitude);
    }

    public function test_a_single_changed_row_updates_all_repeated_references(): void
    {
        foreach ([true, false] as $changeFirst) {
            $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $this->validAddress(), new \DateTimeImmutable());
            $repository = $this->createMock(LocationRepositoryInterface::class);
            $repository->method('findOneById')->willReturn($entry);
            $repository->expects(self::once())->method('add');
            $original = $entry->snapshot();
            $edited = Location::fromArray([...$original->jsonSerialize(), 'latitude' => 0.0, 'longitude' => 0.0]);
            $base = Location::fromArray([...$this->validAddress()->jsonSerialize(), 'house' => '5']);
            $settings = new RouteSettings($base, new Destination($changeFirst ? $edited : $original, 1), new Destination($changeFirst ? $original : $edited, 2));
            $previous = new RouteSettings($base, new Destination($original, 1), new Destination($original, 2));

            $transitions = [];
            $result = $this->catalog($repository)->synchronizeSettings($settings, $previous, [$entry->getId() => $original->snapshotHash()], transitions: $transitions);
            self::assertCount(1, $transitions);
            self::assertSame($original->snapshotHash(), $transitions[$entry->getId()][0]->snapshotHash());
            self::assertSame($entry->snapshot()->snapshotHash(), $transitions[$entry->getId()][1]->snapshotHash());
            foreach ($result->destinations() as $destination) {
                self::assertSame($entry->getId(), (string) $destination->location->id);
                self::assertSame(0.0, $destination->location->latitude);
                self::assertSame(0.0, $destination->location->longitude);
            }
        }
    }

    public function test_missing_coordinate_fields_are_restored_under_the_settings_lock(): void
    {
        $address = Location::fromArray([...$this->validAddress()->jsonSerialize(), 'latitude' => 56.8, 'longitude' => 60.6]);
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $address, new \DateTimeImmutable());
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $original = $entry->snapshot();
        $omitted = Location::fromArray([...$original->jsonSerialize(), 'latitude' => null, 'longitude' => null]);

        $result = $this->catalog($repository)->synchronizeSettings(new RouteSettings($omitted), new RouteSettings($original), baseCoordinatesProvided: false);
        self::assertSame(56.8, $result->base->latitude);
        self::assertSame(60.6, $result->base->longitude);
    }

    public function test_repeated_conflicting_location_changes_are_rejected_before_mutation(): void
    {
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $this->validAddress(), new \DateTimeImmutable());
        $repository = $this->createMock(LocationRepositoryInterface::class);
        $repository->method('findOneById')->willReturn($entry);
        $repository->expects(self::never())->method('add');
        $original = $entry->snapshot();
        $first = Location::fromArray([...$original->jsonSerialize(), 'latitude' => 1.0, 'longitude' => 2.0]);
        $second = Location::fromArray([...$original->jsonSerialize(), 'latitude' => 3.0, 'longitude' => 4.0]);
        $base = Location::fromArray([...$this->validAddress()->jsonSerialize(), 'house' => '5']);
        $settings = new RouteSettings($base, new Destination($first, 1), new Destination($second, 2));

        $this->expectException(LocationSnapshotConflictException::class);
        $this->catalog($repository)->synchronizeSettings($settings, new RouteSettings($base), [$entry->getId() => $original->snapshotHash()]);
    }

    private function legacyEntry(): CatalogLocation
    {
        $entry = new CatalogLocation(Uuid::v7(), WaybillDriverFixture::forOwner('owner'), $this->validAddress(), new \DateTimeImmutable());
        (new \ReflectionProperty(CatalogLocation::class, 'street'))->setValue($entry, 'вцкуа34а');

        return $entry;
    }

    private function validAddress(): Location
    {
        return Location::fromArray(['country' => 'Россия', 'city' => ['name' => 'Москва', 'type' => 'city'], 'street' => 'Лесная', 'house' => '1']);
    }

    private function catalog(LocationRepositoryInterface $repository): LocationCatalog
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn(false);
        $user = $this->createStub(AuthUserFetcherInterface::class);
        $user->method('getAuthUserId')->willReturn('owner');

        $profiles = $this->createStub(DriverProfileRepositoryInterface::class);
        $profiles->method('findByFilter')->willReturn(new PaginationResult([WaybillDriverFixture::forOwner('owner')], 1));

        return new LocationCatalog($repository, new LocationAccessControl(new AccessGuard(new AuthChecker($checker)), $user), $this->createStub(LocationSnapshotSigner::class), $profiles);
    }
}
