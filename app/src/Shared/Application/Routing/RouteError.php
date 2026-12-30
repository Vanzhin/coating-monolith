<?php

declare(strict_types=1);

namespace App\Shared\Application\Routing;

enum RouteError
{
    case InvalidRequest;
    case NotFound;
    case Unavailable;
    case InvalidResponse;
}
