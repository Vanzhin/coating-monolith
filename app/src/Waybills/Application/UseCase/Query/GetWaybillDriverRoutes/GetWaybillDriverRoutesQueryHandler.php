<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetWaybillDriverRoutes;

use App\Shared\Application\Query\QueryHandlerInterface;
use App\Shared\Infrastructure\Exception\AppException;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Domain\Repository\VehicleRepositoryInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Защищённый read-side настроек маршрута текущего водителя автомобиля: выдаёт их
 * только после действующей проверки права на создание/редактирование листа,
 * в отличие от общего GET автомобиля (доступ к которому шире).
 */
final readonly class GetWaybillDriverRoutesQueryHandler implements QueryHandlerInterface
{
    public function __construct(private VehicleRepositoryInterface $vehicles, private WaybillAccessControl $access, private LocationCatalog $locations)
    {
    }

    public function __invoke(GetWaybillDriverRoutesQuery $query): GetWaybillDriverRoutesResult
    {
        $vehicle = $this->vehicles->findOneById($query->vehicleId)
            ?? throw new AppException('Автомобиль не найден.', Response::HTTP_NOT_FOUND);
        if ($query->forCreation) {
            if (!$this->access->canCreateFor($vehicle)) {
                return new GetWaybillDriverRoutesResult(null, null, null);
            }
        } elseif (!$this->access->canEdit($vehicle)) {
            throw new ForbiddenException();
        }

        $driver = $vehicle->driver();

        return new GetWaybillDriverRoutesResult(
            $driver?->getId(),
            $driver?->getOwnerId(),
            null === $driver?->getRouteSettings() ? null : $this->locations->actualizeSettings($driver->getRouteSettings()),
        );
    }
}
