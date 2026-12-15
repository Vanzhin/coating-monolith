<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetWaybillDriverRoutes;

use App\Shared\Application\Query\Query;

final readonly class GetWaybillDriverRoutesQuery extends Query
{
    public function __construct(public string $vehicleId, public bool $forCreation = false)
    {
    }
}
