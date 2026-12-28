<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\UpdateWaybill;

use App\Shared\Application\Command\Command;
use App\Waybills\Application\DTO\WaybillInput;

final readonly class UpdateWaybillCommand extends Command
{
    public function __construct(
        public string $waybillId,
        public int $expectedVersion,
        public WaybillInput $input,
    ) {
    }
}
