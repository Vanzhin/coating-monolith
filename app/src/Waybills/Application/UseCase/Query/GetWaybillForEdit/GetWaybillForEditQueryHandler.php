<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetWaybillForEdit;

use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Application\Query\QueryHandlerInterface;
use App\Shared\Domain\Aggregate\Collection\StringCollection;
use App\Waybills\Application\DTO\WaybillEditData;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\UseCase\Query\GetWaybill\GetWaybillQuery;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use App\Waybills\Domain\Repository\WaybillRepositoryInterface;
use Symfony\Component\Uid\Uuid;

final readonly class GetWaybillForEditQueryHandler implements QueryHandlerInterface
{
    public function __construct(private QueryBusInterface $queries, private WaybillRepositoryInterface $waybills, private LocationRepositoryInterface $locations, private LocationAccessControl $locationAccess)
    {
    }

    public function __invoke(GetWaybillForEditQuery $query): WaybillEditData
    {
        $waybill = $this->queries->execute(new GetWaybillQuery($query->waybillId));
        $previous = $this->predecessor($waybill, $query->withPredecessor || null !== $query->locationIds);

        return new WaybillEditData(
            $waybill,
            $this->waybills->versionOf($waybill),
            $query->withPredecessor ? $previous : null,
            $this->visibleLocations($waybill, $previous, $query->locationIds),
        );
    }

    /** @return array<string, Location> */
    private function visibleLocations(Waybill $waybill, ?RouteLog $previous, ?StringCollection $ids): array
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
            if (null !== $location && $this->locationAccess->canReadForWaybill($location, $waybill, $previous)) {
                $snapshots[$id] = $location->snapshot();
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
