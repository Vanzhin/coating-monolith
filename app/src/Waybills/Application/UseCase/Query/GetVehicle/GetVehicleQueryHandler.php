<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetVehicle;

use App\Shared\Application\Query\QueryHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\LocationViewDTOTransformer;
use App\Waybills\Application\DTO\VehicleDTO;
use App\Waybills\Application\Service\AccessControl\VehicleAccessControl;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Domain\Aggregate\Vehicle\FuelType;
use App\Waybills\Domain\Repository\VehicleRepositoryInterface;
use App\Waybills\Domain\Repository\WaybillRepositoryInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final readonly class GetVehicleQueryHandler implements QueryHandlerInterface
{
    public function __construct(
        private VehicleRepositoryInterface $vehicles,
        private VehicleAccessControl $access,
        private WaybillRepositoryInterface $waybills,
        private WaybillAccessControl $waybillAccess,
        private LocationViewDTOTransformer $locationTransformer,
    ) {
    }

    public function __invoke(GetVehicleQuery $query): VehicleDTO
    {
        if (!$this->access->canAccess()) {
            throw new ForbiddenException();
        }
        $vehicle = Uuid::isValid($query->id) ? $this->vehicles->findOneById($query->id, refresh: $query->requireWaybillCreationAccess) : null;
        if (null === $vehicle) {
            throw new AppException('Автомобиль не найден.', Response::HTTP_NOT_FOUND);
        }
        if ($query->requireWaybillCreationAccess && !$this->waybillAccess->canCreateFor($vehicle)) {
            throw new ForbiddenException();
        }

        $previous = null;
        $suggestedWaybillNumber = null;
        if ($query->forWaybillCreation && $this->waybillAccess->canCreateFor($vehicle)) {
            $previous = $this->waybills->findPredecessor($vehicle);
            $suggestedWaybillNumber = $this->waybills->suggestedNumber($this->waybillAccess->currentUserId());
        }
        $routeStartLocation = $previous?->destination->location ?? $vehicle->currentLocation();

        return new VehicleDTO(
            $vehicle->getId(), $vehicle->getModel(),
            $vehicle->getRegistrationNumber()->value(),
            array_map(static fn (FuelType $fuelType): string => $fuelType->value, $vehicle->getFuelTypes()),
            $vehicle->getConsumptionRate()?->value(),
            $vehicle->currentOdometer(), (string) $vehicle->fuelRemaining(), $this->locationTransformer->fromLocation($vehicle->initialLocation()),
            $vehicle->getDefaultFuelType()->value, null !== $vehicle->driver(), $vehicle->driver()?->getDriverDetails()->fullName->fullString(),
            $this->locationTransformer->fromLocation($routeStartLocation),
            $previous?->date,
            $vehicle->getType()?->value,
            $suggestedWaybillNumber,
            $this->locationTransformer->fromLocation($vehicle->currentLocation()),
        );
    }
}
