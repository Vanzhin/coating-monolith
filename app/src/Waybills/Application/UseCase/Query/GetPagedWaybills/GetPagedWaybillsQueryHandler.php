<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetPagedWaybills;

use App\Shared\Application\Query\QueryHandlerInterface;
use App\Shared\Domain\Repository\Pager;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\DTO\PagedWaybillsDTO;
use App\Waybills\Application\DTO\WaybillListItem;
use App\Waybills\Application\Service\AccessControl\WaybillAccessControl;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;
use App\Waybills\Domain\Repository\WaybillFilter;
use App\Waybills\Domain\Repository\WaybillRepositoryInterface;

final readonly class GetPagedWaybillsQueryHandler implements QueryHandlerInterface
{
    public function __construct(private WaybillRepositoryInterface $waybills, private WaybillAccessControl $access)
    {
    }

    public function __invoke(GetPagedWaybillsQuery $query): PagedWaybillsDTO
    {
        if (!$this->access->canCreate() && !$this->access->isManager()) {
            throw new ForbiddenException();
        }
        $filter = new WaybillFilter(
            driverOwnerId: $this->access->currentUserId(),
            vehicleId: $query->vehicleId,
            pager: Pager::fromPage($query->page, $query->limit),
            locked: $query->locked,
            from: $query->from,
            to: $query->to,
        );

        $result = $this->waybills->findByFilter($filter);

        return new PagedWaybillsDTO(array_map(static fn (Waybill $waybill): WaybillListItem => new WaybillListItem(
            $waybill->getId(),
            $waybill->getNumber(),
            $waybill->period()->from()->format('d.m.Y'),
            $waybill->period()->to()->format('d.m.Y'),
            count($waybill->trips()),
            $waybill->tripDistance(),
            $waybill->vehicleModel(),
            $waybill->vehicleRegistrationNumber()->value(),
            $waybill->isLocked(),
        ), $result->items), $result->total);
    }
}
