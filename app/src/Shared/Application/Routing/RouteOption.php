<?php

declare(strict_types=1);

namespace App\Shared\Application\Routing;

final readonly class RouteOption
{
    /** @param list<RouteLeg> $legs */
    public function __construct(public int $distanceMeters, public ?int $durationSeconds, public array $legs)
    {
    }
}
