<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\FillWaybillRoute;

use App\Shared\Application\Command\Command;
use App\Waybills\Application\UseCase\Command\CreateWaybill\CreateWaybillCommand;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;

final readonly class FillWaybillRouteCommand extends Command
{
    /**
     * @param list<int> $destinationIndexes
     */
    public function __construct(
        public CreateWaybillCommand|UpdateWaybillCommand $command,
        public ?string $destinationMode = null,
        public array $destinationIndexes = [],
        public ?string $snapshotSignature = null,
    ) {
    }
}
