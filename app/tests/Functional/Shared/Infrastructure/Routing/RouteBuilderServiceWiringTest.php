<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\Infrastructure\Routing;

use App\Shared\Application\Routing\BuildRouteRequest;
use App\Shared\Application\Routing\RouteBuilderServiceInterface;
use App\Shared\Application\Routing\RouteError;
use App\Shared\Application\Routing\RoutePoint;
use App\Shared\Infrastructure\Bus\MessageBus;
use App\Shared\Infrastructure\Routing\ValhallaRouteBuilderService;
use App\Tests\Support\CollectingAuditBus;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\DataCollector\HttpClientDataCollector;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RouteBuilderServiceWiringTest extends KernelTestCase
{
    private const string URL = 'http://routing-marker.invalid:8002/base/';
    private const string BODY = '{"trip":{"units":"kilometers","summary":{"length":12.345,"time":123},"legs":[{"summary":{"length":12.345,"time":123}}]},"marker-response":"marker-response"}';

    private CollectingAuditBus $bus;
    private TestHandler $logs;

    protected static function getKernelClass(): string
    {
        return RoutingProfilerKernel::class;
    }

    public function test_disabled_routing_does_not_access_network(): void
    {
        $transport = new MockHttpClient();
        $result = $this->service($transport, false)->buildRoute(self::request());

        self::assertFalse($result->isSuccess());
        self::assertSame(RouteError::Unavailable, $result->getReason());
        self::assertSame(0, $transport->getRequestsCount());
        self::assertSame([], $this->bus->records);
        $this->assertPrivate();
    }

    public function test_container_wires_route_service_with_private_audit_and_transport_options(): void
    {
        $response = new MockResponse(self::BODY, ['debug' => 'marker-debug']);
        $transport = new MockHttpClient($response);
        $result = $this->service($transport)->buildRoute(self::request());

        self::assertTrue($result->isSuccess());
        self::assertSame(12345, $result->getBody()?->routes[0]->distanceMeters);
        self::assertSame(1, $transport->getRequestsCount());
        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame(self::URL.'route', $response->getRequestUrl());
        $options = $response->getRequestOptions();
        self::assertEquals(5, $options['timeout']);
        self::assertEquals(5, $options['max_duration']);
        self::assertSame(0, $options['max_redirects']);
        self::assertFalse($options['extra']['trace_content']);
        self::assertSame([
            ['lat' => 11.123456, 'lon' => 22.234567, 'type' => 'break', 'search_cutoff' => 250],
            ['lat' => 33.345678, 'lon' => 44.456789, 'type' => 'break', 'search_cutoff' => 250],
        ], json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR)['locations']);
        $this->assertAudit(200);
        $this->assertPrivate();
    }

    #[DataProvider('httpFailures')]
    public function test_http_failure_has_no_retry_or_redirect(int $status): void
    {
        $response = new MockResponse('marker-response', [
            'http_code' => $status,
            'debug' => 'marker-debug',
            'response_headers' => ['Retry-After: 0', 'Location: http://marker-redirect.invalid/'],
        ]);
        $transport = new MockHttpClient($response);
        $result = $this->service($transport)->buildRoute(self::request());

        self::assertFalse($result->isSuccess());
        self::assertSame(RouteError::Unavailable, $result->getReason());
        self::assertSame($status, $result->getError()?->code);
        self::assertSame(1, $transport->getRequestsCount());
        self::assertSame(self::URL.'route', $response->getRequestUrl());
        self::assertSame(0, $response->getRequestOptions()['max_redirects']);
        $this->assertAudit($status);
        $this->assertPrivate();
    }

    /** @return iterable<string, array{int}> */
    public static function httpFailures(): iterable
    {
        yield 'unavailable' => [503];
        yield 'redirect' => [307];
    }

    public function test_idle_timeout_during_response_is_not_retried_or_disclosed(): void
    {
        // Пустой чанк MockResponse моделирует idle timeout Symfony HTTP Client.
        $response = new MockResponse([''], ['debug' => 'marker-debug']);
        $transport = new MockHttpClient($response);
        $result = $this->service($transport)->buildRoute(self::request());

        self::assertFalse($result->isSuccess());
        self::assertSame(RouteError::Unavailable, $result->getReason());
        self::assertSame(1, $transport->getRequestsCount());
        $this->assertAudit(null);
        $this->assertPrivate();
    }

    #[DataProvider('transportFailures')]
    public function test_transport_failure_has_no_retry_and_does_not_leak(string $message): void
    {
        $attempts = 0;
        $transport = new MockHttpClient(static function () use ($message, &$attempts): never {
            ++$attempts;
            throw new TransportException($message);
        });
        $result = $this->service($transport)->buildRoute(self::request());

        self::assertFalse($result->isSuccess());
        self::assertSame(RouteError::Unavailable, $result->getReason());
        self::assertNull($result->getError()?->code);
        self::assertSame(1, $attempts);
        $this->assertAudit(null);
        $this->assertPrivate();
    }

    /** @return iterable<string, array{string}> */
    public static function transportFailures(): iterable
    {
        yield 'timeout' => ['marker-error timeout 11.123456'];
        yield 'connection refused' => ['marker-error connection refused 22.234567'];
    }

    private function service(MockHttpClient $transport, bool $enabled = true): RouteBuilderServiceInterface
    {
        $env = $_ENV;
        $server = $_SERVER;
        try {
            $_ENV['ROUTING_ENABLED'] = $_SERVER['ROUTING_ENABLED'] = $enabled ? 'true' : 'false';
            $_ENV['ROUTING_URL'] = $_SERVER['ROUTING_URL'] = self::URL;
            self::bootKernel(['debug' => true]);
            $container = self::getContainer();
            $container->set('http_client.transport', $transport);
            $container->set(MessageBus::class, $this->bus = new CollectingAuditBus());
            $logger = $container->get('logger');
            self::assertInstanceOf(Logger::class, $logger);
            $logger->pushHandler($this->logs = new TestHandler(bubble: false));
            $service = $container->get('test.routing');
            self::assertInstanceOf(ValhallaRouteBuilderService::class, $service);
            self::assertSame($service, $container->get(RouteBuilderServiceInterface::class));

            return $service;
        } finally {
            $_ENV = $env;
            $_SERVER = $server;
        }
    }

    private static function request(): BuildRouteRequest
    {
        return new BuildRouteRequest([new RoutePoint(11.123456, 22.234567), new RoutePoint(33.345678, 44.456789)]);
    }

    private function assertAudit(?int $status): void
    {
        self::assertCount(1, $this->bus->records);
        $record = $this->bus->records[0]->record;
        self::assertSame('routing', $record->clientScope);
        self::assertSame('POST', $record->method);
        self::assertSame('routing.internal', $record->host);
        self::assertSame('/route', $record->path);
        self::assertSame($status, $record->statusCode);
        self::assertNull($record->query);
        self::assertSame([], $record->requestHeaders);
        self::assertNull($record->requestBody);
        self::assertSame([], $record->responseHeaders);
        self::assertNull($record->responseBody);
        self::assertNull($record->errorMessage);
    }

    private function assertPrivate(): void
    {
        $collector = self::getContainer()->get('data_collector.http_client');
        self::assertInstanceOf(HttpClientDataCollector::class, $collector);
        $collector->lateCollect();
        self::assertArrayHasKey('netangels', $collector->getClients());
        self::assertArrayNotHasKey('routing', $collector->getClients());
        self::assertSame(0, $collector->getRequestCount());
        $observed = serialize([$collector->getClients(), $this->bus->records, $this->logs->getRecords()]);
        foreach (['marker-', 'routing-marker.invalid', '11.123456', '22.234567', '33.345678', '44.456789'] as $secret) {
            self::assertStringNotContainsString($secret, $observed);
        }
    }
}
