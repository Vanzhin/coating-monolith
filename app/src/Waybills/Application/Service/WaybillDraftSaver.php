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
        private WaybillValuesBuilder $values,
    ) {
    }

    public function save(UpdateWaybillCommand $command): void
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
        $input = $command->input;
        $values = $this->values->buildForUpdate($input, $waybill);
        // Управляемый лист мог получить несохранённый номер до прямого вызова хендлера.
        $ownerId = $vehicle->driver()?->getOwnerId() ?? throw new \LogicException('У автомобиля путевого листа нет водителя.');
        $this->waybills->lockNumberCounter($ownerId);
        $previous = $this->waybills->findPredecessor($waybill);
        $departure = null === $previous ? $this->locations->actualize($vehicle->initialLocation()) : null;
        $trips = $this->locations->resolveTrips($waybill, $previous, ...$values->trips);
        $route = $this->routes->buildWithDeparture($waybill, $values->period, $previous, $input->routePresent, $departure, ...$trips);
        $operations = $this->refuelings->build($waybill, $values->refuelings);
        $waybill->reviseDraftWithRefuelingOperations($values->period, $input->odometerEnd, $values->fuel, $route, $operations, ...$values->absences);
        if (null !== $input->number) {
            $waybill->changeNumber($input->number);
        }
        $this->waybills->add($waybill);
    }
}
