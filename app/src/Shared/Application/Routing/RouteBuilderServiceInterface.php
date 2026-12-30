<?php

declare(strict_types=1);

namespace App\Shared\Application\Routing;

interface RouteBuilderServiceInterface
{
    public function buildRoute(BuildRouteRequest $request): BuildRouteResult;
}
