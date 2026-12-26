<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\CreateDriverProfile;

use App\Shared\Application\Command\Command;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;

final readonly class CreateDriverProfileCommand extends Command
{
    /** @param list<string> $locationProofs
     *  @param list<bool> $destinationCoordinatesProvided */
    public function __construct(public DriverDetails $driverDetails, public RouteSettings $routeSettings, public array $locationProofs = [], public bool $baseCoordinatesProvided = true, public array $destinationCoordinatesProvided = [])
    {
    }
}
