<?php

declare(strict_types=1);

namespace App\Shared\Application\Routing;

use App\Shared\Application\Query\Query;

final readonly class BuildRouteQuery extends Query
{
    public function __construct(public BuildRouteRequest $request)
    {
    }
}
