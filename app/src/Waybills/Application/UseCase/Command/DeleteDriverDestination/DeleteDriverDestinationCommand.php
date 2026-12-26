<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\DeleteDriverDestination;

use App\Shared\Application\Command\Command;
use Symfony\Component\Uid\Uuid;

final readonly class DeleteDriverDestinationCommand extends Command
{
    public function __construct(public int $index, public ?string $snapshotSignature = null, public ?Uuid $locationId = null)
    {
    }
}
