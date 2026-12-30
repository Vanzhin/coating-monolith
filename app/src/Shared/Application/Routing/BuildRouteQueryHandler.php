<?php

declare(strict_types=1);

namespace App\Shared\Application\Routing;

use App\Shared\Application\Query\QueryHandlerInterface;

final readonly class BuildRouteQueryHandler implements QueryHandlerInterface
{
    public function __construct(private RouteBuilderServiceInterface $routes)
    {
    }

    public function __invoke(BuildRouteQuery $query): BuildRouteResult
    {
        return $this->routes->buildRoute($query->request);
    }
}
