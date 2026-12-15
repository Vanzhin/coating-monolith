<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\ApproveWaybill;

use App\Shared\Application\Command\Command;
use App\Shared\Domain\Aggregate\Collection\StringCollection;
use App\Waybills\Application\UseCase\Command\UpdateWaybill\UpdateWaybillCommand;

/**
 * Утверждает лист. Если переданы изменения формы, сначала сохраняет их —
 * сохранение и утверждение выполняются в одной транзакции.
 */
final readonly class ApproveWaybillCommand extends Command
{
    public function __construct(
        public string $waybillId,
        public ?int $expectedVersion = null,
        public ?UpdateWaybillCommand $changes = null,
        public ?string $locationsReceipt = null,
        public ?StringCollection $locationsProofs = null,
    ) {
    }
}
