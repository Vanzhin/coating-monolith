<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\UpdateDriverDestination;

use App\Shared\Application\Command\Command;
use App\Waybills\Domain\Aggregate\Route\Destination;
use Symfony\Component\Uid\Uuid;

final readonly class UpdateDriverDestinationCommand extends Command
{
    public function __construct(public int $index, public Destination $destination, public ?string $snapshotSignature = null, public ?string $locationProof = null, public bool $coordinatesProvided = true, public bool $withTransitions = false, public ?Uuid $originalLocationId = null)
    {
    }
}
