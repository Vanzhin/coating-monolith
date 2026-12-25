<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\UpdateLocation;

use App\Waybills\Domain\Aggregate\Route\Location;

final readonly class UpdateLocationCommandResult
{
    public function __construct(public Location $location, public ?Location $before = null)
    {
    }
}
