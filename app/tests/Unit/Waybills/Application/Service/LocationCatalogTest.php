<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\Service;

use App\Shared\Application\Security\AccessGuard;
use App\Shared\Application\Security\AuthChecker;
use App\Shared\Domain\Repository\PaginationResult;
use App\Shared\Domain\Security\AuthUserFetcherInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\LocationSnapshotConflictException;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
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
        $entry = new CatalogLocation(Uuid::v7(), 'owner', $address, new \DateTimeImmutable());
        $repository->method('findByFilter')->willReturn(new PaginationResult([$entry], 1));
        $repository->expects(self::never())->method('add');

        self::assertSame($entry->getId(), (string) $this->catalog($repository)->resolve($address)->id);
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

    private function legacyEntry(): CatalogLocation
    {
        $entry = new CatalogLocation(Uuid::v7(), 'owner', $this->validAddress(), new \DateTimeImmutable());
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

        return new LocationCatalog($repository, new LocationAccessControl(new AccessGuard(new AuthChecker($checker)), $user), $this->createStub(LocationSnapshotSigner::class));
    }
}
