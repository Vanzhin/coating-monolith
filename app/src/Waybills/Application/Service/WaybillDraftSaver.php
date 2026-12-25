<?php

declare(strict_types=1);

namespace App\Waybills\Application\Service;

use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;
use App\Waybills\Domain\Repository\VehicleRepositoryInterface;
use App\Waybills\Domain\Repository\WaybillRepositoryInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Сохраняет введённые данные черновика в текущей транзакции вызывающего кода.
 * Транзакцией владеет команда: так сохранение и утверждение идут одной транзакцией.
 */
final readonly class WaybillDraftSaver
{
    public function __construct(
        private WaybillRepositoryInterface $waybills,
        private VehicleRepositoryInterface $vehicles,
        private WaybillAccessControl $access,
        private WaybillRouteBuilder $routes,
        private RefuelingOperationBuilder $refuelings,
        private LocationCatalog $locations,
    ) {
    }

    /** @return array<string, array{before: string, after: string}> */
    public function save(UpdateWaybillCommand $command, string ...$additionalLocationIds): array
    {
        $waybill = $this->waybills->findOneById($command->waybillId)
            ?? throw new AppException('Путевой лист не найден.', Response::HTTP_NOT_FOUND);
        $vehicle = $this->vehicles->findOneById($waybill->vehicleId(), forUpdate: true)
            ?? throw new AppException('Автомобиль путевого листа не найден.', Response::HTTP_NOT_FOUND);
        if (!$this->access->canEdit($vehicle)) {
            throw new ForbiddenException();
        }
        $waybill->assertCanSave($vehicle);
        $waybill->assertEditable();
        if ($this->waybills->versionOf($waybill) !== $command->expectedVersion) {
            throw new AppException('Путевой лист изменился. Обновите данные и повторите операцию.');
        }
        // Управляемый лист мог получить несохранённый номер до прямого вызова хендлера.
        $ownerId = $vehicle->driver()?->getOwnerId() ?? throw new \LogicException('У автомобиля путевого листа нет водителя.');
        $this->waybills->lockNumberCounter($ownerId);
        foreach ($command->trips as $trip) {
            if (null !== $trip->coordinateUpdate?->id) {
                $additionalLocationIds[] = (string) $trip->coordinateUpdate->id;
            }
        }
        $this->locations->lockLocations(...$additionalLocationIds);
        $coordinateUpdates = $this->locations->updateTripCoordinates(...$command->trips);
        $previous = $this->waybills->findPredecessor($waybill);
        $departure = null === $previous ? $this->locations->actualize($vehicle->initialLocation()) : null;
        $trips = $this->locations->resolveTrips($waybill, $previous, ...$command->trips);
        $route = $this->routes->buildWithDeparture($waybill, $command->period, $previous, $command->routePresent, $departure, ...$trips);
        $operations = $this->refuelings->build($waybill, $command->refuelings);
        $waybill->reviseDraftWithRefuelingOperations($command->period, $command->odometerEnd, $command->fuel, $route, $operations, ...$command->absences);
        if (null !== $command->number) {
            $waybill->changeNumber($command->number);
        }
        $this->waybills->add($waybill);

        return $coordinateUpdates;
    }
}
