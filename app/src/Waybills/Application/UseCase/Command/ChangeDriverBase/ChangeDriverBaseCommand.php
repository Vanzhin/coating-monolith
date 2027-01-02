<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\ChangeDriverBase;

use App\Shared\Application\Command\Command;
use App\Waybills\Domain\Aggregate\Route\Location;

final readonly class ChangeDriverBaseCommand extends Command
{
    public function __construct(public Location $base)
    {
    }
}
