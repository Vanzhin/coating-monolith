<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Routing;

use App\Shared\Application\Routing\BuildRouteRequest;
use App\Shared\Application\Routing\BuildRouteResult;
use App\Shared\Application\Routing\RouteError;
use App\Shared\Application\Routing\RoutePoint;
use App\Shared\Infrastructure\Routing\ValhallaRouteBuilderService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ValhallaRouteBuilderServiceTest extends TestCase
{
    public function test_native_routes_alternatives_and_request(): void
    {
        $trip = self::trip(1.2345, 12.5, [[1.2345, 12.5]]);
        $alternate = self::trip(2.3454, 20.4, [[2.3454, 20.4]]);
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($trip, $alternate): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://routing.test/route', $url);
            self::assertEquals([
                'locations' => [
                    ['lat' => 56.1, 'lon' => 60.2, 'type' => 'break', 'search_cutoff' => 250],
                    ['lat' => 55.3, 'lon' => 65.4, 'type' => 'break', 'search_cutoff' => 250],
                ],
                'costing' => 'auto', 'units' => 'kilometers', 'alternates' => 1,
                'directions_type' => 'none', 'shape_format' => 'no_shape',
            ], json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR));

            return new MockResponse(json_encode(['trip' => $trip, 'alternates' => [['trip' => $alternate]]], JSON_THROW_ON_ERROR));
        }, 'https://routing.test/');

        $result = self::service($client)->buildRoute(new BuildRouteRequest([new RoutePoint(56.1, 60.2), new RoutePoint(55.3, 65.4)], 1));
        self::assertTrue($result->isSuccess());
        self::assertNull($result->getError());
        self::assertNull($result->getReason());
        $routes = $result->getBody()->routes;
        self::assertCount(2, $routes);
        self::assertSame(1235, $routes[0]->distanceMeters);
        self::assertSame(13, $routes[0]->durationSeconds);
        self::assertSame(1235, $routes[0]->legs[0]->distanceMeters);
        self::assertSame(13, $routes[0]->legs[0]->durationSeconds);
        self::assertSame(2345, $routes[1]->distanceMeters);
        self::assertSame(20, $routes[1]->durationSeconds);
        self::assertSame(2345, $routes[1]->legs[0]->distanceMeters);
        self::assertSame(1, $client->getRequestsCount());
    }

    public function test_multipoint_preserves_order_and_null_and_zero_values(): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $locations = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR)['locations'];
            self::assertEquals([0, -90, 90], array_column($locations, 'lat'));
            self::assertEquals([0, -180, 180], array_column($locations, 'lon'));

            return new MockResponse(json_encode(['trip' => self::trip(4.5, null, [[0, 0], [4.5, null]])], JSON_THROW_ON_ERROR));
        }, 'https://routing.test/');
        $result = self::service($client)->buildRoute(new BuildRouteRequest([
            new RoutePoint(0, 0), new RoutePoint(-90, -180), new RoutePoint(90, 180),
        ]));

        self::assertTrue($result->isSuccess());
        $route = $result->getBody()->routes[0];
        self::assertSame(4500, $route->distanceMeters);
        self::assertNull($route->durationSeconds);
        self::assertCount(2, $route->legs);
        self::assertSame(0, $route->legs[0]->distanceMeters);
        self::assertSame(0, $route->legs[0]->durationSeconds);
        self::assertSame(4500, $route->legs[1]->distanceMeters);
        self::assertNull($route->legs[1]->durationSeconds);
    }

    public function test_returns_provider_distances_without_comparing_total_to_legs(): void
    {
        $client = new MockHttpClient(new MockResponse(json_encode(['trip' => self::trip(1.1, 10, [[1, 10]])], JSON_THROW_ON_ERROR)), 'https://routing.test/');
        $result = self::service($client)->buildRoute(self::request());

        self::assertTrue($result->isSuccess());
        self::assertSame(1100, $result->getBody()->routes[0]->distanceMeters);
        self::assertSame(1000, $result->getBody()->routes[0]->legs[0]->distanceMeters);
    }

    public function test_forward_and_reverse_are_independent_requests(): void
    {
        $locations = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$locations): MockResponse {
            $locations[] = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR)['locations'];

            return new MockResponse(json_encode(['trip' => self::trip(\count($locations), 1, [[\count($locations), 1]])], JSON_THROW_ON_ERROR));
        }, 'https://routing.test/');
        $a = new RoutePoint(1, 2);
        $b = new RoutePoint(3, 4);
        $service = self::service($client);
        self::assertSame(1000, $service->buildRoute(new BuildRouteRequest([$a, $b]))->getBody()->routes[0]->distanceMeters);
        self::assertSame(2000, $service->buildRoute(new BuildRouteRequest([$b, $a]))->getBody()->routes[0]->distanceMeters);
        self::assertSame(array_reverse($locations[0]), $locations[1]);
        self::assertSame(2, $client->getRequestsCount());
    }

    public function test_disabled_does_not_contact_network(): void
    {
        $client = new MockHttpClient();
        self::assertFailure(self::service($client, false)->buildRoute(self::request()), RouteError::Unavailable);
        self::assertSame(0, $client->getRequestsCount());
    }

    public function test_maximum_point_count_and_alternative_count_are_accepted(): void
    {
        $client = new MockHttpClient([
            new MockResponse(json_encode(['trip' => self::trip(19, 19, array_fill(0, 19, [1, 1]))], JSON_THROW_ON_ERROR)),
            new MockResponse(json_encode([
                'trip' => self::trip(1, 1, [[1, 1]]),
                'alternates' => [
                    ['trip' => self::trip(2, 2, [[2, 2]])],
                    ['trip' => self::trip(3, 3, [[3, 3]])],
                ],
            ], JSON_THROW_ON_ERROR)),
        ], 'https://routing.test/');
        $service = self::service($client);
        $point = new RoutePoint(0, 0);
        self::assertCount(19, $service->buildRoute(new BuildRouteRequest(array_fill(0, 20, $point)))->getBody()->routes[0]->legs);
        self::assertCount(3, $service->buildRoute(new BuildRouteRequest([$point, $point], 2))->getBody()->routes);
        self::assertSame(2, $client->getRequestsCount());
    }

    #[DataProvider('invalidRequests')]
    public function test_invalid_request_never_contacts_network(BuildRouteRequest $request): void
    {
        $client = new MockHttpClient();
        $result = self::service($client)->buildRoute($request);
        self::assertFailure($result, RouteError::InvalidRequest);
        self::assertStringNotContainsString('private-marker', $result->getError()->message);
        self::assertSame(0, $client->getRequestsCount());
    }

    /** @return iterable<string, array{BuildRouteRequest}> */
    public static function invalidRequests(): iterable
    {
        $valid = new RoutePoint(0, 0);
        yield 'no points' => [new BuildRouteRequest([])];
        yield 'one point' => [new BuildRouteRequest([$valid])];
        yield 'too many points' => [new BuildRouteRequest(array_fill(0, 21, $valid))];
        // @phpstan-ignore argument.type (Проверяем отклонение массива, не являющегося списком.)
        yield 'non-list' => [new BuildRouteRequest([1 => $valid, 2 => $valid])];
        // @phpstan-ignore argument.type (Проверяем отклонение элемента неверного типа.)
        yield 'wrong type' => [new BuildRouteRequest([$valid, 'private-marker'])];
        yield 'negative alternatives' => [new BuildRouteRequest([$valid, $valid], -1)];
        yield 'too many alternatives' => [new BuildRouteRequest([$valid, $valid], 3)];
        yield 'alternatives for multipoint' => [new BuildRouteRequest([$valid, $valid, $valid], 1)];
        foreach ([[90.01, 0], [-90.01, 0], [0, 180.01], [0, -180.01], [NAN, 0], [0, NAN], [INF, 0], [0, -INF]] as $index => $coordinates) {
            yield 'coordinates '.$index => [new BuildRouteRequest([$valid, new RoutePoint(...$coordinates)])];
        }
    }

    #[DataProvider('httpErrors')]
    public function test_http_errors_are_classified_without_leaking_body(int $status, string $body, RouteError $reason): void
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $status]), 'https://routing.test/');
        $result = self::service($client)->buildRoute(self::request());
        self::assertFailure($result, $reason);
        self::assertSame($status, $result->getError()->code);
        self::assertStringNotContainsString('private-marker', $result->getError()->message);
        self::assertStringNotContainsString('routing.test', $result->getError()->message);
    }

    /** @return iterable<string, array{int, string, RouteError}> */
    public static function httpErrors(): iterable
    {
        yield 'disconnected graph 170' => [400, '{"error_code":170,"error":"private-marker"}', RouteError::NotFound];
        yield 'no route 171' => [400, '{"error_code":171,"error":"private-marker"}', RouteError::NotFound];
        yield 'no route 442' => [400, '{"error_code":442,"error":"private-marker"}', RouteError::NotFound];
        yield 'other 400' => [400, '{"error_code":100,"error":"private-marker"}', RouteError::InvalidRequest];
        yield 'unknown 400' => [400, '{"error_code":999,"error":"private-marker"}', RouteError::Unavailable];
        yield '500' => [500, 'private-marker', RouteError::Unavailable];
    }

    public function test_transport_failure_is_unavailable_without_leaking_exception(): void
    {
        $client = new MockHttpClient(static function (): never {
            throw new TransportException('private-marker https://routing.test/route');
        }, 'https://routing.test/');
        $result = self::service($client)->buildRoute(self::request());
        self::assertFailure($result, RouteError::Unavailable);
        self::assertStringNotContainsString('private-marker', $result->getError()->message);
        self::assertStringNotContainsString('routing.test', $result->getError()->message);
    }

    #[DataProvider('invalidResponses')]
    public function test_invalid_response_is_rejected_without_leaking_body(string $body): void
    {
        $client = new MockHttpClient(new MockResponse($body), 'https://routing.test/');
        $result = self::service($client)->buildRoute(self::request());
        self::assertFailure($result, RouteError::InvalidResponse);
        self::assertStringNotContainsString('private-marker', $result->getError()->message);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidResponses(): iterable
    {
        yield 'broken json' => ['{"private-marker":'];
        yield 'json null' => ['null'];
        yield 'missing trip' => ['{"private-marker":true}'];
        foreach ([
            'wrong units' => ['units' => 'miles'],
            'missing summary' => ['summary' => null],
            'missing legs' => ['legs' => []],
            'wrong leg' => ['legs' => [['summary' => ['length' => -1, 'time' => 1]]]],
            'negative length' => ['summary' => ['length' => -1, 'time' => 1]],
            'string length' => ['summary' => ['length' => '1', 'time' => 1]],
            'null length' => ['summary' => ['length' => null, 'time' => 1]],
            'overflow length' => ['summary' => ['length' => PHP_INT_MAX, 'time' => 1]],
            'negative time' => ['summary' => ['length' => 1, 'time' => -1]],
            'string time' => ['summary' => ['length' => 1, 'time' => '1']],
            'overflow time' => ['summary' => ['length' => 1, 'time' => PHP_INT_MAX]],
        ] as $name => $change) {
            yield $name => [json_encode(['trip' => array_replace(self::trip(1, 1, [[1, 1]]), $change)], JSON_THROW_ON_ERROR)];
        }
        yield 'infinite number' => ['{"trip":{"units":"kilometers","summary":{"length":1e999,"time":1},"legs":[{"summary":{"length":1,"time":1}}]}}'];
        yield 'unexpected alternative' => [json_encode(['trip' => self::trip(1, 1, [[1, 1]]), 'alternates' => [['trip' => self::trip(2, 2, [[2, 2]])]]], JSON_THROW_ON_ERROR)];
    }

    private static function service(MockHttpClient $client, bool $enabled = true): ValhallaRouteBuilderService
    {
        return new ValhallaRouteBuilderService($client, $enabled, new NullLogger());
    }

    private static function request(): BuildRouteRequest
    {
        return new BuildRouteRequest([new RoutePoint(1, 2), new RoutePoint(3, 4)]);
    }

    private static function assertFailure(BuildRouteResult $result, RouteError $reason): void
    {
        self::assertFalse($result->isSuccess());
        self::assertNull($result->getBody());
        self::assertNotNull($result->getError());
        self::assertSame($reason, $result->getReason());
    }

    /**
     * @param list<array{float, ?float}> $legs
     *
     * @return array{units: string, summary: array{length: float, time: ?float}, legs: list<array{summary: array{length: float, time: ?float}}>}
     */
    private static function trip(float $length, ?float $time, array $legs): array
    {
        return [
            'units' => 'kilometers',
            'summary' => ['length' => $length, 'time' => $time],
            'legs' => array_map(static fn (array $leg): array => ['summary' => ['length' => $leg[0], 'time' => $leg[1]]], $legs),
        ];
    }
}
