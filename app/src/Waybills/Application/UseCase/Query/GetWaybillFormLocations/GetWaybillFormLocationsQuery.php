<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetWaybillFormLocations;

use App\Shared\Application\Query\Query;

final readonly class GetWaybillFormLocationsQuery extends Query
{
    /** @param list<string> $locationIds */
    public function __construct(
        public string $id,
        public bool $forCreation,
        public array $locationIds,
    ) {
    }
}
