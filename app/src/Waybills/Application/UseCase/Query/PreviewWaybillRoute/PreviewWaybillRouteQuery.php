<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\PreviewWaybillRoute;

use App\Shared\Application\Query\Query;
use App\Waybills\Application\DTO\CreateWaybillInput;

final readonly class PreviewWaybillRouteQuery extends Query
{
    /** @param list<string> $destinationIds */
    public function __construct(
        public string $vehicleId,
        public CreateWaybillInput $input,
        public ?string $destinationMode,
        public array $destinationIds,
    ) {
    }
}
