<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetWaybillForEdit;

use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Application\Query\QueryHandlerInterface;
use App\Waybills\Application\DTO\WaybillEditData;
use App\Waybills\Application\UseCase\Query\GetWaybill\GetWaybillQuery;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Repository\WaybillRepositoryInterface;

final readonly class GetWaybillForEditQueryHandler implements QueryHandlerInterface
{
    public function __construct(private QueryBusInterface $queries, private WaybillRepositoryInterface $waybills)
    {
    }

    public function __invoke(GetWaybillForEditQuery $query): WaybillEditData
    {
        $waybill = $this->queries->execute(new GetWaybillQuery($query->waybillId));

        return new WaybillEditData(
            $waybill,
            $this->waybills->versionOf($waybill),
            $this->predecessor($waybill, $query->withPredecessor),
        );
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
