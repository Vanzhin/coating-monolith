<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetWaybillDriverRoutes;

use App\Waybills\Domain\Aggregate\Route\RouteSettings;

final readonly class GetWaybillDriverRoutesResult
{
    public function __construct(
        public ?string $driverId,
        public ?string $driverOwnerId,
        public ?RouteSettings $routeSettings,
    ) {
    }
}
