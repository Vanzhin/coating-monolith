<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\AddDriverDestination;

use App\Shared\Application\Command\Command;
use App\Waybills\Domain\Aggregate\Route\Destination;

final readonly class AddDriverDestinationCommand extends Command
{
    public function __construct(public Destination $destination, public ?string $snapshotSignature = null, public ?string $locationProof = null, public bool $coordinatesProvided = true, public bool $withTransitions = false)
    {
    }
}
