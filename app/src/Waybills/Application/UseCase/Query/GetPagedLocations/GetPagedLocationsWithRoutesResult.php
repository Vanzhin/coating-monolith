<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetPagedLocations;

use App\Shared\Domain\Aggregate\Collection\StringCollection;
use App\Shared\Domain\Repository\PaginationResult;

final readonly class GetPagedLocationsWithRoutesResult extends PaginationResult
{
    /** @param list<object> $items */
    public function __construct(array $items, int $total, public StringCollection $routeIds)
    {
        parent::__construct($items, $total);
    }
}
