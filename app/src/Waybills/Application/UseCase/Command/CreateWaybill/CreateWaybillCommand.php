<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\CreateWaybill;

use App\Shared\Application\Command\Command;
use App\Waybills\Application\DTO\CreateWaybillInput;

final readonly class CreateWaybillCommand extends Command
{
    public function __construct(
        public string $vehicleId,
        public CreateWaybillInput $input,
    ) {
    }
}
