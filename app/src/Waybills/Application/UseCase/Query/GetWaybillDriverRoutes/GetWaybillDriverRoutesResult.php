<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetWaybillDriverRoutes;

use App\Waybills\Application\DTO\WaybillRouteSettingsDTO;

final readonly class GetWaybillDriverRoutesResult
{
    public function __construct(
        public ?WaybillRouteSettingsDTO $routeSettings,
        public bool $canEditRoutes,
    ) {
    }
}
