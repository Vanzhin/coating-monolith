<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetWaybillForEdit;

use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Application\Query\QueryHandlerInterface;
use App\Shared\Application\Service\ServiceError;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\DTO\LocationViewDTO;
use App\Waybills\Application\DTO\LocationViewDTOTransformer;
use App\Waybills\Application\DTO\WaybillDTO;
use App\Waybills\Application\DTO\WaybillDTOTransformer;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\UseCase\Query\GetWaybill\GetWaybillQuery;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use App\Waybills\Domain\Repository\WaybillRepositoryInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Uid\Uuid;

final readonly class GetWaybillForEditQueryHandler implements QueryHandlerInterface
{
    public function __construct(private QueryBusInterface $queries, private WaybillRepositoryInterface $waybills, private LocationRepositoryInterface $locations, private LocationViewDTOTransformer $locationViews, private WaybillDTOTransformer $transformer, private LocationCatalog $catalog)
    {
    }

    public function __invoke(GetWaybillForEditQuery $query): GetWaybillForEditResult
    {
        try {
            return new GetWaybillForEditResult($this->load($query));
        } catch (AppException $exception) {
            if ($exception instanceof HttpExceptionInterface) {
                throw $exception;
            }

            return new GetWaybillForEditResult(new ServiceError($exception->getMessage(), $exception->getCode()));
        }
    }

    private function load(GetWaybillForEditQuery $query): WaybillDTO
    {
        $waybill = $this->queries->execute(new GetWaybillQuery($query->waybillId, refreshVehicle: $query->refreshVehicle));
        $previous = $this->predecessor($waybill, $query->withPredecessor || null !== $query->locationIds);

        $departure = $this->transformer->departureOf($waybill, $previous);
        if (!$waybill->isLocked()) {
            $departure = $this->catalog->actualize($departure);
        }

        $firstTrip = $waybill->trips()[0] ?? null;
        $firstTripDeparture = !$waybill->isLocked() && null !== $firstTrip
            ? $this->catalog->actualize($waybill->departureOf($firstTrip)) : null;

        return $this->transformer->fromWaybill($waybill, $this->waybills->versionOf($waybill), $previous, $departure, $this->visibleLocations($query->locationIds), $firstTripDeparture);
    }

    /** @param list<string>|null $ids
     *  @return array<string, LocationViewDTO> */
    private function visibleLocations(?array $ids): array
    {
        $snapshots = [];
        $seen = [];
        foreach ($ids ?? [] as $id) {
            if (!Uuid::isValid($id)) {
                continue;
            }
            $id = (string) Uuid::fromString($id);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $location = $this->locations->findOneById($id);
            if (null !== $location) {
                $snapshots[$id] = $this->locationViews->fromLocation($location->snapshot());
            }
        }

        return $snapshots;
    }

    private function predecessor(Waybill $waybill, bool $withPredecessor): ?RouteLog
    {
        if (!$withPredecessor) {
            return null;
        }
        if ($waybill->isLocked()) {
            return $waybill->hasRoute() ? $waybill->route()->predecessor() : null;
        }

        return $this->waybills->findPredecessor($waybill);
    }
}
