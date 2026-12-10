<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\Vehicle;

enum VehicleType: string
{
    case Passenger = 'Легковой';
    case Truck = 'Грузовой';
}
