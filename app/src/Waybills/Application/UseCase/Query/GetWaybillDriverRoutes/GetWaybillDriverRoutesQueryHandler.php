<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetWaybillDriverRoutes;

use App\Shared\Application\Query\QueryHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\LocationViewDTOTransformer;
use App\Waybills\Application\DTO\WaybillDestinationDTO;
use App\Waybills\Application\DTO\WaybillRouteSettingsDTO;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Domain\Aggregate\Route\Destination;
use App\Waybills\Domain\Repository\VehicleRepositoryInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Защищённый read-side настроек маршрута текущего водителя автомобиля: выдаёт их
 * только после действующей проверки права на создание/редактирование листа,
 * в отличие от общего GET автомобиля (доступ к которому шире).
 */
final readonly class GetWaybillDriverRoutesQueryHandler implements QueryHandlerInterface
{
    public function __construct(private VehicleRepositoryInterface $vehicles, private WaybillAccessControl $access, private LocationCatalog $locations, private LocationViewDTOTransformer $transformer)
    {
    }

    public function __invoke(GetWaybillDriverRoutesQuery $query): GetWaybillDriverRoutesResult
    {
        $vehicle = $this->vehicles->findOneById($query->vehicleId)
            ?? throw new AppException('Автомобиль не найден.', Response::HTTP_NOT_FOUND);
        if ($query->forCreation) {
            if (!$this->access->canCreateFor($vehicle)) {
                return new GetWaybillDriverRoutesResult(null, false);
            }
        } elseif (!$this->access->canEdit($vehicle)) {
            throw new ForbiddenException();
        }

        $driver = $vehicle->driver();

        $settings = $driver?->getRouteSettings();
        if (null === $settings) {
            return new GetWaybillDriverRoutesResult(null, false);
        }
        $settings = $this->locations->actualizeSettings($settings);
        $destinations = array_map(fn (Destination $destination): WaybillDestinationDTO => new WaybillDestinationDTO(
            $this->transformer->fromLocation($destination->location), $destination->distance, $destination->enterprise,
        ), $settings->destinations());

        return new GetWaybillDriverRoutesResult(
            new WaybillRouteSettingsDTO(null === $settings->base ? null : $this->transformer->fromLocation($settings->base), $destinations),
            $driver->getOwnerId() === $this->access->currentUserId(),
        );
    }
}
