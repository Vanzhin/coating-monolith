<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteLog;
use App\Waybills\Domain\Aggregate\Waybill\Waybill;

final readonly class WaybillEditData
{
    /** @param array<string, Location> $locations */
    public function __construct(public Waybill $waybill, public int $version, public ?RouteLog $predecessor = null, public array $locations = [])
    {
    }
}
