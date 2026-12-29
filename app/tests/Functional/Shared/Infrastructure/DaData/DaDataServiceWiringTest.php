<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\Infrastructure\DaData;

use App\Shared\Application\DaData\DaDataServiceInterface;
use App\Shared\Application\DaData\PartyStatus;
use App\Shared\Application\DaData\PartySuggestOptions;
use App\Shared\Domain\Aggregate\Collection\StringCollection;
use App\Shared\Infrastructure\Bus\MessageBus;
use App\Shared\Infrastructure\DaData\DaDataService;
use App\Tests\Support\CollectingAuditBus;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\DataCollector\HttpClientDataCollector;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final class DaDataServiceWiringTest extends KernelTestCase
{
    private const string TOKEN = 'marker-token';
    private const string QUERY = 'marker-query';
    private const string BODY = '{"suggestions":[{"value":"marker-response","unrestricted_value":"marker-full","data":{}}]}';
    private const string PARTY_BODY = '{"suggestions":[{"value":"marker-party","data":{"address":{"value":"marker-address","data":{"city":"marker-city"}}}}]}';

    private CollectingAuditBus $bus;
    private TestHandler $logs;

    protected static function getKernelClass(): string
    {
        return DaDataProfilerKernel::class;
    }

    public function test_missing_token_does_not_prevent_boot_or_consume_quota(): void
    {
        $transport = new MockHttpClient();
        $service = $this->service($transport, '  ');
        $result = $service->suggestAddress(self::QUERY);

        self::assertFalse($result->isSuccess());
        self::assertSame('Ключ DaData не настроен.', $result->getError()?->message);
        self::assertSame(0, $transport->getRequestsCount());
        self::assertSame([], $this->bus->records);
        self::assertSame(30, $this->remainingTokens());
    }

    public function test_container_wires_private_scope_and_charges_each_attempt(): void
    {
        $success = new MockResponse(self::BODY, ['debug' => 'marker-debug']);
        $first = self::busy();
        $transport = new MockHttpClient([$first, $success]);
        $service = $this->service($transport);

        $result = $service->suggestAddress(self::QUERY);
        self::assertTrue($result->isSuccess());
        self::assertSame('marker-response', $result->getBody()?->first()?->value);
        self::assertSame(2, $transport->getRequestsCount());
        self::assertSame(28, $this->remainingTokens());
        self::assertSame('POST', $success->getRequestMethod());
        self::assertSame('https://suggestions.dadata.ru/suggestions/api/4_1/rs/suggest/address', $success->getRequestUrl());
        $options = $success->getRequestOptions();
        self::assertContains('Authorization: Token '.self::TOKEN, $options['headers']);
        self::assertContains('Content-Type: application/json', $options['headers']);
        self::assertContains('Accept: application/json', $options['headers']);
        self::assertSame(self::QUERY, json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR)['query']);
        self::assertEquals(2, $options['timeout']);
        // Symfony вычитает длительность предыдущей попытки перед повтором.
        self::assertEquals(3, $first->getRequestOptions()['max_duration']);
        self::assertGreaterThan(0, $options['max_duration']);
        self::assertLessThanOrEqual(3, $options['max_duration']);
        self::assertSame(0, $options['max_redirects']);
        self::assertFalse($options['extra']['trace_content']);
        self::assertCount(2, $this->bus->records);
        self::assertSame(503, $this->bus->records[0]->record->statusCode);
        self::assertSame(200, $this->bus->records[1]->record->statusCode);
        self::assertSame('dadata', $this->bus->records[1]->record->clientScope);
        $this->assertPrivate();
    }

    public function test_local_limit_blocks_retry_before_transport_and_audit(): void
    {
        $transport = new MockHttpClient([self::busy(), new MockResponse(self::BODY)]);
        $service = $this->service($transport);
        $this->limiter()->create()->consume(29)->ensureAccepted();
        $result = $service->suggestAddress(self::QUERY);

        self::assertFalse($result->isSuccess());
        self::assertSame('Превышен локальный лимит запросов к DaData.', $result->getError()?->message);
        self::assertNull($result->getError()->code);
        self::assertSame(1, $transport->getRequestsCount());
        self::assertCount(1, $this->bus->records);
        self::assertSame(503, $this->bus->records[0]->record->statusCode);
        $this->assertPrivate();
    }

    public function test_party_and_address_share_the_wired_client_and_retry_quota(): void
    {
        $first = self::busy();
        $partyResponse = new MockResponse(self::PARTY_BODY, ['debug' => 'marker-debug']);
        $addressResponse = new MockResponse(self::BODY);
        $transport = new MockHttpClient([$first, $partyResponse, $addressResponse]);
        $service = $this->service($transport);
        $options = new PartySuggestOptions(statuses: [PartyStatus::Active]);

        $party = $service->suggestParty(self::QUERY, 5, $options);
        $address = $service->suggestAddress(self::QUERY);

        self::assertTrue($party->isSuccess());
        self::assertNull($party->getError());
        $suggestion = $party->getBody()?->first();
        self::assertNotNull($suggestion);
        self::assertNotNull($suggestion->address);
        self::assertSame('marker-party', $suggestion->value);
        self::assertSame('marker-address', $suggestion->address->value);
        self::assertSame('marker-city', $suggestion->address->data?->city?->name);
        self::assertTrue($address->isSuccess());
        self::assertSame('marker-response', $address->getBody()?->first()?->value);
        self::assertSame(3, $transport->getRequestsCount());
        self::assertSame(27, $this->remainingTokens());

        foreach ([$first, $partyResponse] as $response) {
            self::assertSame('POST', $response->getRequestMethod());
            self::assertSame('https://suggestions.dadata.ru/suggestions/api/4_1/rs/suggest/party', $response->getRequestUrl());
            $request = $response->getRequestOptions();
            self::assertContains('Authorization: Token '.self::TOKEN, $request['headers']);
            self::assertContains('Content-Type: application/json', $request['headers']);
            self::assertContains('Accept: application/json', $request['headers']);
            self::assertSame(['query' => self::QUERY, 'count' => 5, 'status' => ['ACTIVE']], json_decode($request['body'], true, flags: JSON_THROW_ON_ERROR));
            self::assertEquals(2, $request['timeout']);
            self::assertSame(0, $request['max_redirects']);
            self::assertFalse($request['extra']['trace_content']);
        }
        self::assertSame('https://suggestions.dadata.ru/suggestions/api/4_1/rs/suggest/address', $addressResponse->getRequestUrl());
        self::assertCount(3, $this->bus->records);
        foreach ($this->bus->records as $message) {
            self::assertSame('dadata', $message->record->clientScope);
            self::assertNull($message->record->query);
            self::assertSame([], $message->record->requestHeaders);
            self::assertNull($message->record->requestBody);
            self::assertSame([], $message->record->responseHeaders);
            self::assertNull($message->record->responseBody);
        }
        self::assertSame([503, 200, 200], array_map(static fn ($message) => $message->record->statusCode, $this->bus->records));
        $this->assertPrivate();
    }

    public function test_address_consumes_shared_quota_and_blocks_party_retry(): void
    {
        $transport = new MockHttpClient([new MockResponse(self::BODY), self::busy(), new MockResponse(self::PARTY_BODY)]);
        $service = $this->service($transport);
        $this->limiter()->create()->consume(28)->ensureAccepted();

        self::assertTrue($service->suggestAddress(self::QUERY)->isSuccess());
        $party = $service->suggestParty(self::QUERY, options: new PartySuggestOptions(statuses: [PartyStatus::Active]));

        self::assertFalse($party->isSuccess());
        self::assertNull($party->getBody());
        $error = $party->getError();
        self::assertNotNull($error);
        self::assertSame('Превышен локальный лимит запросов к DaData.', $error->message);
        self::assertNull($error->code);
        self::assertSame(2, $transport->getRequestsCount());
        self::assertSame(0, $this->remainingTokens());
        self::assertCount(2, $this->bus->records);
        self::assertSame(200, $this->bus->records[0]->record->statusCode);
        self::assertSame(503, $this->bus->records[1]->record->statusCode);
        $this->assertPrivate();
    }

    #[DataProvider('failureStatuses')]
    public function test_party_http_failure_is_safe_and_uses_the_wired_retry_policy(int $status, int $requests): void
    {
        $transport = new MockHttpClient(static fn () => new MockResponse('marker-party-error', [
            'http_code' => $status,
            'response_headers' => ['Retry-After: 0', 'Location: https://marker-redirect.invalid/'],
        ]));
        $result = $this->service($transport)->suggestParty(self::QUERY, options: new PartySuggestOptions(statuses: [PartyStatus::Active]));

        self::assertFalse($result->isSuccess());
        self::assertNull($result->getBody());
        self::assertSame($status, $result->getError()?->code);
        self::assertSame($requests, $transport->getRequestsCount());
        self::assertSame(30 - $requests, $this->remainingTokens());
        self::assertCount($requests, $this->bus->records);
        self::assertStringNotContainsString('marker-', serialize($result));
        $this->assertPrivate();
    }

    public function test_party_transport_error_does_not_expose_integration_frame_arguments(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        self::assertNotFalse($previous);
        $failure = null;
        try {
            $transport = new MockHttpClient(static function () use (&$failure): never {
                $failure = new TransportException('marker-exception');
                throw $failure;
            });
            $options = new PartySuggestOptions(statuses: [PartyStatus::Active], locations: new StringCollection('marker-location'));
            $result = $this->service($transport)->suggestParty(self::QUERY, options: $options);
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }

        self::assertFalse($result->isSuccess());
        self::assertNull($result->getBody());
        self::assertSame('Не удалось получить ответ DaData.', $result->getError()?->message);
        self::assertStringNotContainsString('marker-', serialize($result));
        self::assertCount(1, $this->bus->records);
        self::assertInstanceOf(TransportException::class, $failure);
        $frames = array_filter($failure->getTrace(), static fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'App\\Shared\\Infrastructure\\'));
        self::assertNotEmpty($frames);
        self::assertStringNotContainsString('marker-', print_r($frames, true));
        $this->assertPrivate();
    }

    #[DataProvider('limiterFailures')]
    public function test_limiter_failure_prevents_transport_and_audit(string $stage): void
    {
        $transport = new MockHttpClient();
        $factory = $this->createMock(RateLimiterFactoryInterface::class);
        $error = new \RuntimeException('marker-storage');
        if ('create' === $stage) {
            $factory->expects(self::once())->method('create')->willThrowException($error);
        } else {
            $limiter = $this->createMock(LimiterInterface::class);
            $limiter->expects(self::once())->method('consume')->with(1)->willThrowException($error);
            $factory->expects(self::once())->method('create')->willReturn($limiter);
        }
        $service = $this->service($transport, limiter: $factory);
        $result = $service->suggestAddress(self::QUERY);

        self::assertFalse($result->isSuccess());
        self::assertSame('Недоступен лимитер запросов к DaData.', $result->getError()?->message);
        self::assertNull($result->getError()->code);
        self::assertSame(0, $transport->getRequestsCount());
        self::assertSame([], $this->bus->records);
        $this->assertPrivate();
    }

    /** @return iterable<int, array{string}> */
    public static function limiterFailures(): iterable
    {
        yield ['create'];
        yield ['consume'];
    }

    #[DataProvider('failureStatuses')]
    public function test_failure_does_not_disclose_markers_or_follow_redirects(int $status, int $requests): void
    {
        $transport = new MockHttpClient(static fn () => new MockResponse('marker-response', [
            'http_code' => $status,
            'response_headers' => ['Retry-After: 0', 'Location: https://marker-redirect.invalid/'],
        ]));
        $result = $this->service($transport)->suggestAddress(self::QUERY);

        self::assertFalse($result->isSuccess());
        self::assertSame($status, $result->getError()?->code);
        self::assertSame($requests, $transport->getRequestsCount());
        self::assertCount($requests, $this->bus->records);
        self::assertStringNotContainsString('marker-', serialize($result));
        $this->assertPrivate();
    }

    /** @return iterable<int, array{int, int}> */
    public static function failureStatuses(): iterable
    {
        yield [307, 1];
        yield [308, 1];
        yield [403, 1];
        yield [429, 3];
        yield [500, 1];
        yield [503, 3];
    }

    public function test_transport_error_does_not_expose_arguments_of_integration_frames(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        self::assertNotFalse($previous);
        $failure = null;
        try {
            $transport = new MockHttpClient(static function () use (&$failure): never {
                $failure = new TransportException('marker-exception');
                throw $failure;
            });
            $result = $this->service($transport)->suggestAddress(self::QUERY);
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
        self::assertFalse($result->isSuccess());
        self::assertSame('Не удалось получить ответ DaData.', $result->getError()?->message);
        self::assertCount(1, $this->bus->records);
        self::assertInstanceOf(TransportException::class, $failure);
        $frames = array_filter($failure->getTrace(), static fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'App\\Shared\\Infrastructure\\'));
        self::assertNotEmpty($frames);
        self::assertStringNotContainsString('marker-', print_r($frames, true));
        $this->assertPrivate();
    }

    private function service(MockHttpClient $transport, string $token = self::TOKEN, ?RateLimiterFactoryInterface $limiter = null): DaDataServiceInterface
    {
        $env = $_ENV;
        $server = $_SERVER;
        try {
            $_ENV['DADATA_API_TOKEN'] = $_SERVER['DADATA_API_TOKEN'] = $token;
            $_ENV['DADATA_BASE_URL'] = $_SERVER['DADATA_BASE_URL'] = 'https://suggestions.dadata.ru/suggestions/api/4_1/rs/';
            self::bootKernel(['debug' => true]);
            $container = self::getContainer();
            $container->set('http_client.transport', $transport);
            $container->set(MessageBus::class, $this->bus = new CollectingAuditBus());
            $logger = $container->get('logger');
            self::assertInstanceOf(Logger::class, $logger);
            $logger->pushHandler($this->logs = new TestHandler(bubble: false));
            if (null !== $limiter) {
                $container->set('limiter.dadata_suggestions', $limiter);
            }
            $service = $container->get(DaDataServiceInterface::class);
            self::assertInstanceOf(DaDataService::class, $service);

            return $service;
        } finally {
            $_ENV = $env;
            $_SERVER = $server;
        }
    }

    private function limiter(): RateLimiterFactoryInterface
    {
        return self::getContainer()->get('limiter.dadata_suggestions');
    }

    private function remainingTokens(): int
    {
        return $this->limiter()->create()->consume(0)->getRemainingTokens();
    }

    private function assertPrivate(): void
    {
        $collector = self::getContainer()->get('data_collector.http_client');
        self::assertInstanceOf(HttpClientDataCollector::class, $collector);
        $collector->lateCollect();
        self::assertArrayHasKey('netangels', $collector->getClients());
        self::assertArrayNotHasKey('dadata', $collector->getClients());
        self::assertSame(0, $collector->getRequestCount());
        self::assertStringNotContainsString('marker-', serialize($collector->getClients()));
        self::assertStringNotContainsString('marker-', serialize([$this->bus->records, $this->logs->getRecords()]));
    }

    private static function busy(): MockResponse
    {
        return new MockResponse('marker-busy', ['http_code' => 503, 'response_headers' => ['Retry-After: 0']]);
    }
}
