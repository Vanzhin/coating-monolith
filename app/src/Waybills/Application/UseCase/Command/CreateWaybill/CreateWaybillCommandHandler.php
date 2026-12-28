<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\CreateWaybill;

use App\Shared\Application\Command\CommandHandlerInterface;
use App\Shared\Domain\ValueObject\DateTimeInterval;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\WaybillOperationDTO;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\RefuelingOperationBuilder;
use App\Waybills\Application\Service\WaybillCreationValuesBuilder;
use App\Waybills\Application\Service\WaybillRouteBuilder;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Repository\VehicleRepositoryInterface;
use App\Waybills\Domain\Repository\WaybillRepositoryInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final readonly class CreateWaybillCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private VehicleRepositoryInterface $vehicles,
        private WaybillRepositoryInterface $waybills,
        private WaybillAccessControl $access,
        private WaybillRouteBuilder $routes,
        private RefuelingOperationBuilder $refuelings,
        private LocationCatalog $locations,
        private WaybillCreationValuesBuilder $values,
    ) {
    }

    public function __invoke(CreateWaybillCommand $command): CreateWaybillResult
    {
        return new CreateWaybillResult(new WaybillOperationDTO($this->waybills->transactional(fn (): string => $this->create($command))));
    }

    private function create(CreateWaybillCommand $command): string
    {
        if (!$this->access->canCreate()) {
            throw new ForbiddenException();
        }
        $vehicle = $this->vehicles->findOneById($command->vehicleId, forUpdate: true)
            ?? throw new AppException('Автомобиль не найден.', Response::HTTP_NOT_FOUND);
        if (!$this->access->canCreateFor($vehicle)) {
            throw new ForbiddenException();
        }
        $input = $command->input;
        $values = $this->values->build($input, (string) $vehicle->fuelRemaining());
        $ownerId = $vehicle->driver()?->getOwnerId() ?? throw new \LogicException('У автомобиля путевого листа нет водителя.');
        $this->waybills->lockNumberCounter($ownerId);
        $number = $input->number ?? $this->waybills->nextNumber($this->access->currentUserId());
        $waybill = Waybill::createDraft(Uuid::v7(), $number, $vehicle, new DateTimeInterval($values->period->from(), $values->period->to()));
        $previous = $this->waybills->findPredecessor($waybill);
        $departure = null === $previous ? $this->locations->actualize($vehicle->initialLocation()) : null;
        $trips = $this->locations->resolveTrips($waybill, $previous, ...$values->trips);
        $route = $this->routes->buildWithDeparture($waybill, $values->period, $previous, $input->routePresent, $departure, ...$trips);
        $operations = $this->refuelings->build($waybill, $values->refuelings);
        $waybill->reviseDraftWithRefuelingOperations($values->period, $input->odometerEnd, $values->fuel, $route, $operations, ...$values->absences);
        $this->waybills->add($waybill);

        return $waybill->getId();
    }
}
