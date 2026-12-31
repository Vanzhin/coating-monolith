<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\ApproveWaybill;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\WaybillOperationDTO;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\WaybillDraftSaver;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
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
        private LocationCatalog $locations,
    ) {
    }

    public function __invoke(ApproveWaybillCommand $command): WaybillOperationDTO
    {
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
        $trips = $waybill->trips();
        $last = [] === $trips ? null : $trips[array_key_last($trips)];
        if (null !== $last && null === $last->destination->location->id) {
            $address = $this->locations->resolveExact($last->destination->location);
            $trips[array_key_last($trips)] = new RouteLog(
                $last->id, $last->vehicle, $last->previous, $last->date,
                new Destination($address, $last->destination->distance), $last->origin,
                null === $last->previous ? $last->departure() : null,
            );
            $waybill->setTrips(...$trips);
            $this->waybills->add($waybill);
        }
        $approved = $this->waybills->finalize($waybill);

        return new WaybillOperationDTO($command->waybillId, $approved);
    }
}
