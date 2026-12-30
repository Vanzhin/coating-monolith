<?php

declare(strict_types=1);

namespace App\Shared\Application\Routing;

final readonly class RouteLeg
{
    public function __construct(public int $distanceMeters, public ?int $durationSeconds)
    {
    }
}
