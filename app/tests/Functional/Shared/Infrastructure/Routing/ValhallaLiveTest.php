<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\Infrastructure\Routing;

use App\Shared\Application\Routing\BuildRouteRequest;
use App\Shared\Application\Routing\RouteError;
use App\Shared\Application\Routing\RoutePoint;
use App\Shared\Infrastructure\Routing\ValhallaRouteBuilderService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\HttpClient;

final class ValhallaLiveTest extends TestCase
{
    public function test_local_valhalla_builds_both_directions_and_reports_points_outside_the_graph(): void
    {
        if ('1' !== getenv('ROUTING_LIVE_TEST')) {
            self::markTestSkipped('Для проверки нужна работающая локальная Valhalla и ROUTING_LIVE_TEST=1.');
        }

        $service = new ValhallaRouteBuilderService(
            HttpClient::createForBaseUri('http://valhalla:8002/', ['timeout' => 5, 'max_duration' => 5, 'max_redirects' => 0]),
            true,
            new NullLogger(),
        );
        $a = new RoutePoint(56.83893, 60.59747);
        $b = new RoutePoint(55.44101, 65.34112);
        $c = new RoutePoint(55.16444, 61.43684);

        foreach ([[$a, $b], [$b, $a], [$a, $c, $b]] as $points) {
            $result = $service->buildRoute(new BuildRouteRequest($points, 2 === \count($points) ? 2 : 0));
            self::assertTrue($result->isSuccess());
            $options = $result->getBody();
            self::assertNotNull($options);
            self::assertNotEmpty($options->routes);
            foreach ($options->routes as $route) {
                self::assertGreaterThan(0, $route->distanceMeters);
                self::assertCount(\count($points) - 1, $route->legs);
            }
        }

        // Москва вне пилотного графа УрФО, но внутри лимита дистанции сервиса.
        $missing = $service->buildRoute(new BuildRouteRequest([$a, new RoutePoint(55.7558, 37.6173)]));
        self::assertFalse($missing->isSuccess());
        self::assertSame(RouteError::NotFound, $missing->getReason());
    }
}
