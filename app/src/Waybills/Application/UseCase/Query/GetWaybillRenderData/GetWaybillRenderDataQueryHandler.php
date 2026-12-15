<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetWaybillRenderData;

use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Application\Query\QueryHandlerInterface;
use App\Shared\Domain\Templating\RenderData;
use App\Waybills\Application\Service\LocationCatalog;
use App\Waybills\Application\Service\WaybillRenderDataProjector;
use App\Waybills\Application\UseCase\Query\GetWaybill\GetWaybillQuery;

final readonly class GetWaybillRenderDataQueryHandler implements QueryHandlerInterface
{
    public function __construct(private QueryBusInterface $queries, private WaybillRenderDataProjector $projector, private LocationCatalog $locations)
    {
    }

    public function __invoke(GetWaybillRenderDataQuery $query): RenderData
    {
        $waybill = $this->queries->execute(new GetWaybillQuery($query->waybillId));
        $firstTrip = $waybill->trips()[0] ?? null;
        $departure = !$waybill->isLocked() && null !== $firstTrip
            ? $this->locations->actualize($waybill->departureOf($firstTrip))
            : null;

        return $this->projector->project($waybill, $departure);
    }
}
