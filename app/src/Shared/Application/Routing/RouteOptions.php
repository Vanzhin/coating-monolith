<?php

declare(strict_types=1);

namespace App\Shared\Application\Routing;

final readonly class RouteOptions
{
    /** @param list<RouteOption> $routes */
    public function __construct(public array $routes)
    {
    }
}
