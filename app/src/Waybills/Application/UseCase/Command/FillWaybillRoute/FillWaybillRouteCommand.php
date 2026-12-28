<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\FillWaybillRoute;

use App\Shared\Application\Command\Command;
use App\Waybills\Application\DTO\WaybillInput;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;

final readonly class FillWaybillRouteCommand extends Command
{
    /**
     * @param list<string> $destinationIds
     */
    public function __construct(
        public WaybillInput|UpdateWaybillCommand $input,
        public ?string $destinationMode = null,
        public array $destinationIds = [],
        public ?string $vehicleId = null,
    ) {
    }
}
