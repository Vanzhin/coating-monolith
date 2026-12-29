<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetWaybillForEdit;

use App\Shared\Application\Query\Query;

final readonly class GetWaybillForEditQuery extends Query
{
    /** @param list<string>|null $locationIds */
    public function __construct(public string $waybillId, public bool $withPredecessor = false, public ?array $locationIds = null, public bool $refreshVehicle = false)
    {
    }
}
