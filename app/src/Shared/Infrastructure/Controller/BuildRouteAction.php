<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Controller;

use App\Shared\Application\Query\QueryBusInterface;
use App\Shared\Application\Routing\BuildRouteQuery;
use App\Shared\Application\Routing\BuildRouteRequest;
use App\Shared\Application\Routing\BuildRouteResult;
use App\Shared\Application\Routing\RoutePoint;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/cabinet/route/build', name: 'app_cabinet_route_build', methods: ['POST'])]
final readonly class BuildRouteAction
{
    public function __construct(private QueryBusInterface $queries)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        if ('json' !== $request->getContentTypeFormat()) {
            return new JsonResponse(['message' => 'Ожидается JSON.'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return new JsonResponse(['message' => 'Некорректный JSON.'], Response::HTTP_BAD_REQUEST);
        }
        $points = $data['points'] ?? null;
        $alternates = $data['alternates'] ?? 0;
        if (!is_array($points) || !array_is_list($points) || !is_int($alternates)) {
            return new JsonResponse(['message' => 'Некорректные параметры маршрута.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $routePoints = [];
        foreach ($points as $point) {
            if (!is_array($point) || !is_numeric($point['latitude'] ?? null) || !is_numeric($point['longitude'] ?? null)) {
                return new JsonResponse(['message' => 'Некорректные параметры маршрута.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $routePoints[] = new RoutePoint((float) $point['latitude'], (float) $point['longitude']);
        }

        /** @var BuildRouteResult $result */
        $result = $this->queries->execute(new BuildRouteQuery(new BuildRouteRequest($routePoints, $alternates)));
        if (!$result->isSuccess()) {
            return new JsonResponse(['message' => $result->getError()?->message], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return new JsonResponse(['routes' => $result->getBody()->routes]);
    }
}
