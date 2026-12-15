<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\ApproveWaybill;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Application\Service\WaybillDraftSaver;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use App\Waybills\Domain\Repository\VehicleRepositoryInterface;
use App\Waybills\Domain\Repository\WaybillRepositoryInterface;
use Symfony\Component\HttpFoundation\Response;

final readonly class ApproveWaybillCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private WaybillRepositoryInterface $waybills,
        private VehicleRepositoryInterface $vehicles,
        private WaybillAccessControl $access,
        private WaybillDraftSaver $saver,
        private LocationRepositoryInterface $locations,
        private LocationSnapshotSigner $signer,
    ) {
    }

    public function __invoke(ApproveWaybillCommand $command): bool
    {
        return $this->waybills->transactional(function () use ($command): bool {
            if (null !== $command->changes && $command->changes->waybillId !== $command->waybillId) {
                throw new AppException('Нельзя утвердить один путевой лист, сохранив изменения другого.');
            }
            if (null !== $command->changes) {
                $this->saver->save($command->changes);
            }

            $waybill = $this->waybills->findOneById($command->waybillId)
                ?? throw new AppException('Путевой лист не найден.', Response::HTTP_NOT_FOUND);
            $vehicle = $this->vehicles->findOneById($waybill->vehicleId(), forUpdate: true)
                ?? throw new AppException('Автомобиль путевого листа не найден.', Response::HTTP_NOT_FOUND);
            if (!$this->access->canEdit($vehicle)) {
                throw new ForbiddenException();
            }
            $waybill->assertCanSave($vehicle);
            if (null === $command->changes && null !== $command->expectedVersion && $this->waybills->versionOf($waybill) !== $command->expectedVersion) {
                throw new AppException('Путевой лист изменился. Обновите данные и повторите операцию.');
            }

            $this->assertSeenLocationsUnchanged($waybill, $command);

            return $this->waybills->finalize($waybill);
        });
    }

    /**
     * Сверяет справочные точки, показанные пользователю, с актуальными данными
     * в той же транзакции, что и утверждение. Изменение любой из них требует
     * явного подтверждения — иначе лист зафиксировал бы не то, что видел водитель.
     */
    private function assertSeenLocationsUnchanged(Waybill $waybill, ApproveWaybillCommand $command): void
    {
        $seen = $this->signer->verify($this->context($waybill->getId()), $command->locationsReceipt ?? '');
        if (null === $seen) {
            throw $this->locationsChanged();
        }
        foreach ($command->locationsProofs ?? [] as $proof) {
            $selected = $this->signer->verify(LocationSnapshotSigner::SELECTION_CONTEXT.$this->access->currentUserId(), $proof);
            if (null === $selected || 1 !== count($selected)) {
                throw $this->locationsChanged();
            }
            foreach ($selected as $id => $hash) {
                if (isset($seen[$id]) && !hash_equals($seen[$id], $hash)) {
                    throw $this->locationsChanged();
                }
                $seen[$id] = $hash;
            }
        }
        $this->addManuallyEnteredLocations($seen, $waybill, $command->changes);
        $departure = $waybill->hasRoute() ? $waybill->route()->first()?->departure() : null;
        if (null !== $departure?->id && !isset($seen[(string) $departure->id])) {
            throw $this->locationsChanged();
        }
        foreach ($waybill->trips() as $trip) {
            $location = $trip->destination->location;
            if (null !== $location->id && !isset($seen[(string) $location->id])) {
                throw $this->locationsChanged();
            }
        }

        ksort($seen);
        foreach ($seen as $id => $hash) {
            $location = $this->locations->findOneById($id, forUpdate: true);
            if (null === $location || !hash_equals($hash, $location->snapshot()->snapshotHash())) {
                throw $this->locationsChanged();
            }
        }

        foreach ($waybill->trips() as $trip) {
            $location = $trip->destination->location;
            if (null !== $location->id && isset($seen[(string) $location->id])
                && !hash_equals($seen[(string) $location->id], $location->snapshotHash())) {
                throw $this->locationsChanged();
            }
        }
    }

    /** @param array<string, string> $seen */
    private function addManuallyEnteredLocations(array &$seen, Waybill $waybill, ?UpdateWaybillCommand $changes): void
    {
        if (null === $changes) {
            return;
        }
        foreach ($waybill->trips() as $index => $trip) {
            $input = $changes->trips[$index] ?? null;
            $location = $trip->destination->location;
            if (null === $input || null !== $input->destination->location->id || null === $location->id) {
                continue;
            }
            if (!$input->destination->location->hasSameDescription($location)) {
                throw $this->locationsChanged();
            }
            $seen[(string) $location->id] ??= $location->snapshotHash();
        }
    }

    private function locationsChanged(): AppException
    {
        return new AppException('Данные точек маршрута изменились. Обновите страницу и проверьте лист.');
    }

    private function context(string $waybillId): string
    {
        return 'waybill-approve-v1|'.$this->access->currentUserId().'|'.$waybillId;
    }
}
