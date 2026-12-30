<?php

declare(strict_types=1);

namespace App\Shared\Application\Routing;

final readonly class BuildRouteRequest
{
    /** @param list<RoutePoint> $points */
    public function __construct(public array $points, public int $alternates = 0)
    {
    }
}
