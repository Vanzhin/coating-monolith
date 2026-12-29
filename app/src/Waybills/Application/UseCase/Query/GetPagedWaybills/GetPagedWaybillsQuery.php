<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetPagedWaybills;

use App\Shared\Application\Query\Query;

final readonly class GetPagedWaybillsQuery extends Query
{
    public function __construct(
        public ?string $vehicleId = null,
        public int $page = 1,
        public int $limit = 10,
        public ?bool $locked = null,
        public ?string $from = null,
        public ?string $to = null,
    ) {
    }
}
