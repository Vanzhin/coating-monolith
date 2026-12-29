<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetPagedLocations;

use App\Shared\Application\Query\QueryHandlerInterface;
use App\Shared\Domain\Aggregate\Collection\StringCollection;
use App\Shared\Domain\Repository\Pager;
use App\Shared\Domain\Repository\PaginationResult;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverProfile;
use App\Waybills\Domain\Aggregate\Location\Location;
use App\Waybills\Domain\Repository\DriverProfileRepositoryInterface;
use App\Waybills\Domain\Repository\LocationFilter;
use App\Waybills\Domain\Repository\LocationRepositoryInterface;
use App\Waybills\Domain\Repository\ProfileFilter;

final readonly class GetPagedLocationsQueryHandler implements QueryHandlerInterface
{
    public function __construct(private LocationRepositoryInterface $locations, private LocationAccessControl $access, private DriverProfileRepositoryInterface $profiles)
    {
    }

    public function __invoke(GetPagedLocationsQuery $query): PaginationResult
    {
        $filter = $query->filter;
        $ownerId = $this->access->currentUserId();
        if (!$query->includeRoutes) {
            return $this->locations->findByFilter(new LocationFilter($ownerId, $filter->search, $filter->pager));
        }

        $profile = $this->profiles->findByFilter(new ProfileFilter($ownerId, Pager::fromPage(1, 1)))->items[0] ?? null;
        assert(null === $profile || $profile instanceof DriverProfile);
        $ids = [];
        foreach ($profile?->getDestinations() ?? [] as $destination) {
            if (null !== $destination->location->id) {
                $ids[] = (string) $destination->location->id;
            }
        }
        $routeIds = new StringCollection(...$ids);
        $result = $this->locations->findByFilter(new LocationFilter($ownerId, $filter->search, $filter->pager, $routeIds));
        $routeIdSet = array_fill_keys($ids, true);
        $pageRouteIds = [];
        foreach ($result->items as $location) {
            assert($location instanceof Location);
            if (isset($routeIdSet[$location->getId()])) {
                $pageRouteIds[] = $location->getId();
            }
        }

        return new GetPagedLocationsWithRoutesResult($result->items, $result->total, new StringCollection(...$pageRouteIds));
    }
}
