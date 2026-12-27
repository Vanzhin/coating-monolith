<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetPagedVehicles;

use App\Shared\Application\Query\Query;

final readonly class GetPagedVehiclesQuery extends Query
{
    public function __construct(
        public ?string $search = null,
        public int $page = 1,
        public int $limit = 10,
        public ?string $driverOwnerId = null,
        public ?string $availableToOwnerId = null,
        public bool $currentDriverOnly = false,
        public bool $availableToCurrentDriver = false,
    ) {
    }
}
