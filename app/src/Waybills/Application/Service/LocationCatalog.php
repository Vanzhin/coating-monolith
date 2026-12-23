<?php

declare(strict_types=1);

namespace App\Waybills\Application\Service;

use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\TripInput;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Domain\Aggregate\Location\Location as CatalogLocation;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Route\RouteLogOrigin;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Repository\LocationFilter;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Разрешение ссылок на общий справочник точек.
 *
 * В «Моих маршрутах» и черновиках поездок точка хранится ссылкой: адрес берётся
 * из актуальной записи справочника при каждом чтении и сохранении. Утверждённые
 * листы содержат собственные снимки и справочник не перечитывают.
 */
final readonly class LocationCatalog
{
    public function __construct(
        private LocationRepositoryInterface $locations,
        private LocationAccessControl $access,
        private LocationSnapshotSigner $signer,
    ) {
    }

    /** Можно ли редактировать конкретную существующую точку справочника текущему пользователю. */
    public function canEditReference(Location $reference): bool
    {
        if (null === $reference->id) {
            return false;
        }
        $location = $this->locations->findOneById((string) $reference->id);

        return null !== $location && $this->access->canEdit($location);
    }

    /**
     * Проверяет подписанные снимки точек, которые пользователь видел в форме, и
     * возвращает карту id → хеш. Пустые подписи пропускаются: для нового адреса
     * без идентификатора подпись не нужна, а попытка изменить существующую точку
     * без подтверждения ниже отклоняется.
     *
     * @return array<string, string>
     */
    public function seenLocations(string ...$proofs): array
    {
        $seen = [];
        foreach ($proofs as $proof) {
            if ('' === $proof) {
                continue;
            }
            $verified = $this->signer->verify(LocationSnapshotSigner::SELECTION_CONTEXT.$this->access->currentUserId(), $proof);
            if (null === $verified) {
                throw new LocationSnapshotConflictException();
            }
            foreach ($verified as $id => $hash) {
                if (isset($seen[$id]) && !hash_equals($seen[$id], $hash)) {
                    throw new LocationSnapshotConflictException();
                }
                $seen[$id] = $hash;
            }
        }

        return $seen;
    }

    /** Найти точку в справочнике или создать новую; изменение адреса создаёт новую точку. */
    public function resolve(Location $address): Location
    {
        return $this->resolveAddress($address, inferMissingCoordinates: true);
    }

    /** Как resolve(), но не восстанавливает координаты по совпадению адреса. */
    public function resolveExact(Location $address): Location
    {
        return $this->resolveAddress($address, inferMissingCoordinates: false);
    }

    /**
     * Актуальные данные точки по ссылке. Права на редактирование не требуются:
     * точка уже связана с данными водителя, доступ к ней сохраняется и после
     * смены владельца справочной записи.
     */
    public function actualize(Location $reference): Location
    {
        if (null === $reference->id) {
            return $reference;
        }
        $location = $this->locations->findOneById((string) $reference->id);

        // Ссылка без записи справочника остаётся читаемой: так сохраняются прежние
        // данные и точки, созданные до появления справочника.
        return null === $location ? $reference : $location->snapshot();
    }

    /** Точка, выбранная из личного справочника: доступ проверяется повторно. */
    public function actualizeForSelection(Uuid $id): Location
    {
        return $this->actualizeReference(Location::reference($id), []);
    }

    public function actualizeSettings(RouteSettings $settings): RouteSettings
    {
        return new RouteSettings(
            $this->actualize($settings->base),
            ...array_map(fn (Destination $destination): Destination => $this->actualizeDestination($destination), $settings->destinations()),
        );
    }

    public function actualizeDestination(Destination $destination): Destination
    {
        return new Destination($this->actualize($destination->location), $destination->distance);
    }

    /**
     * Ищет точку из настроек маршрута, которая изменилась после того, как её видел
     * пользователь. Нужна для честного сообщения о конфликте: подпись списка
     * направлений устарела, и интерфейс должен показать актуальную версию точки.
     *
     * @param list<string> $proofs
     */
    public function changedSeenLocation(array $proofs, RouteSettings $settings): ?Location
    {
        $seen = $this->seenLocations(...$proofs);
        $locations = [$settings->base, ...array_map(static fn (Destination $destination): Location => $destination->location, $settings->destinations())];
        foreach ($locations as $location) {
            if (null === $location->id || !isset($seen[(string) $location->id])) {
                continue;
            }
            $current = $this->findById($location->id)->snapshot();
            if (!hash_equals($seen[(string) $location->id], $current->snapshotHash())) {
                return $current;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $seenLocations проверенные хеши точек, которые видел пользователь
     */
    public function synchronizeSettings(RouteSettings $settings, ?RouteSettings $previous = null, array $seenLocations = []): RouteSettings
    {
        $linkedIds = $this->linkedIds($previous);
        $this->assertSettingsLocationsAccessible($settings, $linkedIds);
        $this->lockSettingsLocations($settings);
        $destinations = [];
        foreach ($settings->destinations() as $destination) {
            $destinations[] = new Destination(
                $this->synchronize($destination->location, $linkedIds, $previous, $seenLocations),
                $destination->distance,
            );
        }

        return new RouteSettings($this->synchronize($settings->base, $linkedIds, $previous, $seenLocations), ...$destinations);
    }

    /** @param array<string, true> $linkedIds */
    private function assertSettingsLocationsAccessible(RouteSettings $settings, array $linkedIds): void
    {
        $locations = [$settings->base, ...array_map(static fn (Destination $destination): Location => $destination->location, $settings->destinations())];
        foreach ($locations as $address) {
            if (null === $address->id) {
                continue;
            }
            $location = $this->findById($address->id);
            if (!isset($linkedIds[(string) $address->id]) && !$this->access->canEdit($location)) {
                throw new ForbiddenException();
            }
        }
    }

    /** @return list<TripInput> */
    public function resolveTrips(?Waybill $waybill, ?RouteLog $previous, TripInput ...$trips): array
    {
        $trips = $this->restoreTripCoordinates($waybill, $waybill?->vehicle()->driver()?->getRouteSettings(), $previous, ...$trips);
        $originals = [];
        foreach ($waybill?->trips() ?? [] as $trip) {
            $originals[(string) $trip->id] = $trip->destination->location;
        }

        return array_map(function (TripInput $trip) use ($originals, $waybill, $previous): TripInput {
            $address = $trip->destination->location;
            $original = null === $trip->id ? null : ($originals[(string) $trip->id] ?? null);
            if (null !== $original && $original->hasSameIdentity($address) && $original->hasSameDescription($address)) {
                // Форма не передаёт координаты: для той же точки они берутся из справочника.
                $address = $address->withCoordinatesFromUnchangedAddress($original);
                $location = $this->sameAddress($original, $address) ? $original : $this->resolveAddress($address->withId(null), inferMissingCoordinates: false);
            } elseif (null !== ($known = $this->findRouteLocation($waybill, $previous, $address)) && $this->sameAddress($known, $address)) {
                $address->assertCompleteAddress();
                $location = $known;
            } else {
                $location = $this->resolve($address);
            }

            return $this->withTripLocation($trip, $location);
        }, $trips);
    }

    /** @return list<TripInput> */
    public function restoreTripCoordinates(?Waybill $waybill, ?RouteSettings $settings, ?RouteLog $previous, TripInput ...$trips): array
    {
        $originals = [];
        foreach ($waybill?->trips() ?? [] as $trip) {
            $originals[(string) $trip->id] = $trip->destination->location;
        }
        $linkedIds = $this->tripLinkedIds($waybill, $settings, $previous);

        return array_map(function (TripInput $trip) use ($settings, $originals, $waybill, $previous, $linkedIds): TripInput {
            $address = $trip->destination->location;
            if ($address->isReference()) {
                return $this->withTripLocation($trip, $this->actualizeReference($address, $linkedIds));
            }
            $original = null === $trip->id ? null : ($originals[(string) $trip->id] ?? null);
            if (null !== $original && $original->hasSameIdentity($address) && $original->hasSameDescription($address)) {
                return $trip;
            }
            if (null !== $settings && null !== $trip->originalDestination) {
                $configured = $settings->findUnchangedLocation($address);
                if (null !== $configured) {
                    return $this->withTripLocation($trip, $address->withCoordinatesFromUnchangedAddress($configured));
                }
            }
            if (null !== $address->id) {
                return $this->withTripLocation($trip, $address->reconcileWithCatalog($this->actualize($address)));
            }
            $known = $this->findRouteLocation($waybill, $previous, $address);
            if (null !== $known) {
                return $this->withTripLocation($trip, $address->withCoordinatesFromUnchangedAddress($known));
            }
            if (null === $settings || (RouteLogOrigin::Automatic !== $trip->origin && null === $trip->originalDestination)) {
                return $trip;
            }

            return $this->withTripLocation($trip, $settings->restoreCoordinatesForUnchangedLocation($address));
        }, $trips);
    }

    private function withTripLocation(TripInput $trip, Location $location): TripInput
    {
        $original = $trip->originalDestination;
        if (null !== $original && $this->sameAddress($original->location, $location) && $original->location->samePlace($location)) {
            $original = new Destination($location, $original->distance);
        }

        return new TripInput(
            $trip->id,
            $trip->date,
            new Destination($location, $trip->destination->distance),
            $trip->origin,
            $trip->pairId,
            $trip->originalDate,
            $original,
        );
    }

    /**
     * Точка из сохранённых настроек маршрута. Ссылка всегда читается из справочника;
     * для точки без ссылки ищется или создаётся запись, а изменённый адрес связанной
     * точки сохраняется сразу — отдельной операцией редактирования справочника.
     *
     * @param array<string, true>   $linkedIds
     * @param array<string, string> $seenLocations
     */
    private function synchronize(Location $address, array $linkedIds, ?RouteSettings $previous, array $seenLocations): Location
    {
        if ($address->isReference()) {
            return $this->actualizeReference($address, $linkedIds);
        }
        if (null === $address->id) {
            $address = $previous?->restoreCoordinatesForUnchangedLocation($address) ?? $address;
            $unchanged = $previous?->findUnchangedLocation($address);
            if (null !== $unchanged && $this->sameAddress($unchanged, $address)) {
                return $unchanged;
            }

            return $this->resolve($address);
        }
        $location = $this->findById($address->id);
        $wasLinked = isset($linkedIds[(string) $address->id]);
        $canEdit = $this->access->canEdit($location);
        if (!$wasLinked && !$canEdit) {
            throw new ForbiddenException();
        }
        $current = $location->snapshot();
        if ($address->hasSameDescription($current)) {
            if (!$wasLinked) {
                $current->assertCompleteAddress();
            }

            return $current;
        }
        if (!$canEdit) {
            return $this->resolve($address->withId(null));
        }

        $seenHash = $seenLocations[(string) $address->id] ?? null;
        if (null === $seenHash) {
            throw new LocationSnapshotConflictException($current);
        }
        // Строка уже перечитана под блокировкой в этой же транзакции: между
        // открытием формы и сохранением точку мог изменить другой редактор.
        if (!hash_equals($seenHash, $current->snapshotHash())) {
            throw new LocationSnapshotConflictException($current);
        }
        $location->change($address->withCoordinatesFromUnchangedAddress($current), new \DateTimeImmutable());
        $this->locations->add($location);

        return $location->snapshot();
    }

    /**
     * Блокирует все существующие точки настроек в устойчивом порядке id до любых
     * изменений, чтобы две операции с несколькими точками не захватили их крест-накрест.
     */
    private function lockSettingsLocations(RouteSettings $settings): void
    {
        $ids = [];
        $locations = [$settings->base, ...array_map(static fn (Destination $destination): Location => $destination->location, $settings->destinations())];
        foreach ($locations as $location) {
            if (null !== $location->id) {
                $ids[(string) $location->id] = true;
            }
        }
        ksort($ids);
        foreach (array_keys($ids) as $id) {
            $this->locations->findOneById($id, forUpdate: true);
        }
    }

    /** @return array<string, true> */
    private function linkedIds(?RouteSettings $settings): array
    {
        if (null === $settings) {
            return [];
        }
        $ids = [];
        $locations = [$settings->base, ...array_map(static fn (Destination $destination): Location => $destination->location, $settings->destinations())];
        foreach ($locations as $location) {
            if (null !== $location->id) {
                $ids[(string) $location->id] = true;
            }
        }

        return $ids;
    }

    /**
     * Ссылка из формы: чужую точку нельзя использовать, если она не была связана
     * с этими данными раньше — поиск отдаёт только доступные водителю записи.
     *
     * @param array<string, true> $linkedIds
     */
    private function actualizeReference(Location $reference, array $linkedIds): Location
    {
        if (null === $reference->id) {
            return $reference;
        }
        $location = $this->findById($reference->id);
        if (!isset($linkedIds[(string) $reference->id]) && !$this->access->canEdit($location)) {
            throw new ForbiddenException();
        }

        $snapshot = $location->snapshot();
        if (!isset($linkedIds[(string) $reference->id])) {
            $snapshot->assertCompleteAddress();
        }

        return $snapshot;
    }

    /** @return array<string, true> */
    private function tripLinkedIds(?Waybill $waybill, ?RouteSettings $settings, ?RouteLog $previous): array
    {
        $ids = $this->linkedIds($settings);
        if (null !== $previous && null !== $previous->destination->location->id) {
            $ids[(string) $previous->destination->location->id] = true;
        }
        foreach ($waybill?->trips() ?? [] as $trip) {
            if (null !== $trip->destination->location->id) {
                $ids[(string) $trip->destination->location->id] = true;
            }
        }

        return $ids;
    }

    private function resolveAddress(Location $address, bool $inferMissingCoordinates): Location
    {
        if (!$address->isReference()) {
            $address = $address->validated();
        }
        if (null !== $address->id) {
            $location = $this->findById($address->id);
            if (!$this->access->canEdit($location)) {
                throw new ForbiddenException();
            }
            $current = $location->snapshot();
            if ($address->isReference()) {
                $current->assertCompleteAddress();

                return $current;
            }
            if ($inferMissingCoordinates) {
                $address = $address->withCoordinatesFromUnchangedAddress($current);
            }
            if ($this->sameAddress($current, $address)) {
                return $current;
            }

            return $this->resolveAddress($address->withId(null), $inferMissingCoordinates);
        }

        $ownerId = $this->access->currentUserId();
        $existing = $this->locations->findByFilter(new LocationFilter(ownerId: $ownerId));
        $matchingAddresses = [];
        foreach ($existing->items as $location) {
            $snapshot = $location->snapshot();
            if ((!$inferMissingCoordinates || $address->hasCoordinates()) && $this->sameAddress($snapshot, $address)) {
                return $snapshot;
            }
            if ($inferMissingCoordinates && !$address->hasCoordinates() && $snapshot->hasSameDescription($address)) {
                $matchingAddresses[] = $snapshot;
            }
        }
        if (1 === count($matchingAddresses)) {
            return $matchingAddresses[0];
        }

        $location = new CatalogLocation(Uuid::v7(), $ownerId, $address, new \DateTimeImmutable());
        $this->locations->add($location);

        return $location->snapshot();
    }

    private function findById(Uuid $id): CatalogLocation
    {
        return $this->locations->findOneById((string) $id)
            ?? throw new AppException('Точка маршрута не найдена.');
    }

    private function findRouteLocation(?Waybill $waybill, ?RouteLog $previous, Location $address): ?Location
    {
        $candidates = [];
        if (null !== $previous) {
            $candidates[] = $previous->destination->location;
        }
        if (null !== $waybill) {
            $candidates[] = $waybill->vehicle()->initialLocation();
            foreach ($waybill->trips() as $trip) {
                $candidates[] = $trip->destination->location;
            }
        }
        $match = null;
        foreach ($candidates as $candidate) {
            if (!$candidate->hasSameIdentity($address) || !$candidate->hasSameDescription($address)) {
                continue;
            }
            if ($address->hasCoordinates() && !$address->hasSameCoordinates($candidate)) {
                continue;
            }
            if (null !== $match && !$match->hasSameCoordinates($candidate)) {
                return null;
            }
            $match = $candidate;
        }

        return $match;
    }

    private function sameAddress(Location $left, Location $right): bool
    {
        return $left->hasSameDescription($right) && $left->hasSameCoordinates($right);
    }
}
