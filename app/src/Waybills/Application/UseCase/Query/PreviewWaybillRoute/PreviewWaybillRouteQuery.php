<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\PreviewWaybillRoute;

use App\Shared\Application\Query\Query;
use App\Waybills\Application\DTO\WaybillInput;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;

final readonly class PreviewWaybillRouteQuery extends Query
{
    /** @param list<string> $destinationIds */
    public function __construct(
        public string $vehicleId,
        public WaybillInput|UpdateWaybillCommand $input,
        public ?string $destinationMode,
        public array $destinationIds,
    ) {
    }
}
