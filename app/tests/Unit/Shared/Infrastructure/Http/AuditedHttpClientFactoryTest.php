<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Http;

use App\Shared\Application\Message\MessageBusInterface;
use App\Shared\Domain\Message\MessageInterface;
use App\Shared\Infrastructure\Http\Audit\RequestSnapshotStore;
use App\Shared\Infrastructure\Http\AuditedHttpClientFactory;
use App\Shared\Infrastructure\Http\HttpHeaderRedactor;
use App\Tests\Support\CollectingAuditBus;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class AuditedHttpClientFactoryTest extends TestCase
{
    public function test_success_records_single_attempt_with_request_and_response(): void
    {
        $bus = new CollectingAuditBus();
        $client = $this->factory($bus)->wrap(
            new MockHttpClient([new MockResponse('{"ok":true}', ['http_code' => 200])]),
            'test_scope',
        );

        $response = $client->request('POST', 'https://api.example.com/v1/extract', [
            'json' => ['q' => 'hello'],
            'headers' => ['Authorization' => 'Bearer secret'],
        ]);
        self::assertSame('{"ok":true}', $response->getContent());

        self::assertCount(1, $bus->records);
        $record = $bus->records[0]->record;
        self::assertSame(1, $record->attemptNumber);
        self::assertSame('test_scope', $record->clientScope);
        self::assertSame('POST', $record->method);
        self::assertSame('api.example.com', $record->host);
        self::assertSame('/v1/extract', $record->path);
        self::assertSame(200, $record->statusCode);
        self::assertSame('{"q":"hello"}', $record->requestBody);
        self::assertSame('{"ok":true}', $record->responseBody);
        self::assertSame(HttpHeaderRedactor::REDACTED, $record->requestHeaders['Authorization'] ?? null);
    }

    public function test_failure_then_success_records_two_attempts_same_correlation(): void
    {
        $bus = new CollectingAuditBus();
        $client = $this->factory($bus)->wrap(
            new MockHttpClient([
                new MockResponse('err', ['http_code' => 500]),
                new MockResponse('{"ok":true}', ['http_code' => 200]),
            ]),
            'test_scope',
        );

        $response = $client->request('GET', 'https://api.example.com/v1/ping');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"ok":true}', $response->getContent());

        self::assertCount(2, $bus->records);
        $first = $bus->records[0]->record;
        $second = $bus->records[1]->record;
        self::assertSame($first->correlationId, $second->correlationId, 'попытки одного запроса связаны');
        self::assertSame(1, $first->attemptNumber);
        self::assertSame(500, $first->statusCode);
        self::assertSame(2, $second->attemptNumber);
        self::assertSame(200, $second->statusCode);
    }

    public function test_audit_failure_does_not_break_the_call(): void
    {
        $bus = new class implements MessageBusInterface {
            public function executeMessages(MessageInterface ...$messages): void
            {
                throw new \RuntimeException('audit sink down');
            }

            public function execute(Envelope $envelope): void
            {
            }
        };
        $client = $this->factory($bus)->wrap(
            new MockHttpClient([new MockResponse('{"ok":true}', ['http_code' => 200])]),
            'test_scope',
        );

        $response = $client->request('GET', 'https://api.example.com/v1/ping');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"ok":true}', $response->getContent());
    }

    /** @param non-empty-list<int> $statuses */
    #[DataProvider('postAttempts')]
    public function test_metadata_only_records_each_post_attempt_without_sensitive_data(array $statuses): void
    {
        $bus = new CollectingAuditBus();
        $log = new TestHandler();
        $store = new RequestSnapshotStore();
        $transport = new MockHttpClient(array_map(static fn (int $status) => new MockResponse('private-response', [
            'http_code' => $status,
            'response_headers' => ['X-Response: private-header'],
        ]), $statuses));
        $client = $this->factory($bus, new Logger('test', [$log]), store: $store)->wrap(
            $transport, 'private_scope', 'metadata_only', 'fixed.test', '/search',
        );

        $response = $client->request('POST', 'https://private-host.test/private-path?q=private-query', [
            'json' => ['query' => 'private-address'],
            'headers' => ['Authorization' => 'Token private-key', 'X-Request' => 'private-extra'],
        ]);
        self::assertSame($statuses[array_key_last($statuses)], $response->getStatusCode());
        self::assertSame('private-response', $response->getContent(false));
        self::assertSame(\count($statuses), $transport->getRequestsCount());
        self::assertCount($transport->getRequestsCount(), $bus->records);
        $id = $bus->records[0]->record->correlationId;
        self::assertNotEmpty($id);
        self::assertNull($store->get($id));
        foreach ($bus->records as $index => $message) {
            $record = $message->record;
            self::assertSame($id, $record->correlationId);
            self::assertSame($index + 1, $record->attemptNumber);
            self::assertSame($statuses[$index], $record->statusCode);
            self::assertSame('private_scope', $record->clientScope);
            self::assertSame('POST', $record->method);
            self::assertSame('fixed.test', $record->host);
            self::assertSame('/search', $record->path);
            self::assertNull($record->query);
            self::assertSame([], $record->requestHeaders);
            self::assertSame([], $record->responseHeaders);
            self::assertNull($record->requestBody);
            self::assertNull($record->responseBody);
            self::assertNull($record->errorMessage);
            self::assertNull($record->errorClass);
        }
        self::assertStringNotContainsString('private-', serialize([$bus->records, $log->getRecords()]));
    }

    /** @return iterable<string, array{non-empty-list<int>}> */
    public static function postAttempts(): iterable
    {
        yield 'success' => [[200]];
        yield 'forbidden' => [[403]];
        yield 'POST 500 is not retried' => [[500]];
        yield 'gateway recovered' => [[502, 200]];
        yield 'service recovered' => [[503, 200]];
        yield 'retries exhausted' => [[503, 503, 503]];
        yield 'rate limit lifted' => [[429, 200]];
        yield 'rate limit exhausted' => [[429, 429, 429]];
    }

    public function test_final_status_is_recorded_when_the_caller_skips_the_error_body(): void
    {
        $bus = new CollectingAuditBus();
        $transport = new MockHttpClient(static fn () => new MockResponse('private-body', ['http_code' => 503]));
        $client = $this->factory($bus)->wrap($transport, 'test', 'metadata_only');

        self::assertSame(503, $client->request('POST', 'https://example.test/')->getStatusCode());
        self::assertSame(3, $transport->getRequestsCount());
        self::assertCount(3, $bus->records);
        self::assertSame(503, $bus->records[2]->record->statusCode);
    }

    public function test_unknown_audit_mode_cannot_fall_back_to_capturing_bodies(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->factory(new CollectingAuditBus())->wrap(new MockHttpClient(), 'test', 'metadata_typo');
    }

    public function test_scope_can_disable_retries_without_changing_other_clients(): void
    {
        $bus = new CollectingAuditBus();
        $factory = $this->factory($bus);
        $routingTransport = new MockHttpClient(static fn () => new MockResponse('private', ['http_code' => 503]));
        $dadataTransport = new MockHttpClient([
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('ok'),
        ]);
        $routing = $factory->wrap($routingTransport, 'routing', 'metadata_only', 'routing.internal', '/route', maxRetries: 0);
        $dadata = $factory->wrap($dadataTransport, 'dadata', 'metadata_only');

        self::assertSame(503, $routing->request('POST', 'http://private.test/route')->getStatusCode());
        self::assertSame('ok', $dadata->request('POST', 'https://example.test/')->getContent());
        self::assertSame(1, $routingTransport->getRequestsCount());
        self::assertSame(2, $dadataTransport->getRequestsCount());
        self::assertCount(3, $bus->records);
        self::assertSame('routing.internal', $bus->records[0]->record->host);
        self::assertSame('/route', $bus->records[0]->record->path);
        self::assertNull($bus->records[0]->record->responseBody);
    }

    public function test_negative_scope_retry_count_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->factory(new CollectingAuditBus())->wrap(new MockHttpClient(), 'routing', maxRetries: -1);
    }

    public function test_scope_retry_override_applies_to_network_errors_with_audit_disabled(): void
    {
        $bus = new CollectingAuditBus();
        $transport = new MockHttpClient(static fn () => new MockResponse('', [
            'error' => 'network error', 'primary_ip' => '',
        ]));
        $client = $this->factory($bus, enabled: false)->wrap($transport, 'routing', 'metadata_only', maxRetries: 1);

        try {
            $client->request('POST', 'http://example.test/route')->getContent();
            self::fail('Ожидалась сетевая ошибка.');
        } catch (TransportExceptionInterface) {
            self::assertSame(2, $transport->getRequestsCount());
            self::assertSame([], $bus->records);
        }
    }

    public function test_metadata_only_separates_overlapping_requests(): void
    {
        $bus = new CollectingAuditBus();
        $transport = new MockHttpClient([new MockResponse('a'), new MockResponse('b')]);
        $client = $this->factory($bus)->wrap($transport, 'test', 'metadata_only');
        $first = $client->request('POST', 'https://example.test/a');
        $second = $client->request('POST', 'https://example.test/b');

        self::assertSame('b', $second->getContent());
        self::assertSame('a', $first->getContent());
        self::assertCount(2, $bus->records);
        self::assertNotSame($bus->records[0]->record->correlationId, $bus->records[1]->record->correlationId);
        self::assertSame(1, $bus->records[0]->record->attemptNumber);
        self::assertSame(1, $bus->records[1]->record->attemptNumber);
    }

    public function test_metadata_only_records_failure_during_request_and_propagates_it(): void
    {
        $bus = new CollectingAuditBus();
        $log = new TestHandler();
        $failure = new TransportException('private-exception');
        $transport = new MockHttpClient(static fn () => throw $failure);
        $client = $this->factory($bus, new Logger('test', [$log]))->wrap($transport, 'test', 'metadata_only');

        try {
            $client->request('POST', 'https://example.test/private-url');
            self::fail('Ожидалась сетевая ошибка при отправке.');
        } catch (TransportExceptionInterface $e) {
            self::assertSame($failure, $e);
        }
        self::assertCount(1, $bus->records);
        self::assertSame(TransportException::class, $bus->records[0]->record->errorClass);
        self::assertNull($bus->records[0]->record->statusCode);
        self::assertStringNotContainsString('private-', serialize([$bus->records, $log->getRecords()]));
    }

    #[DataProvider('networkFailures')]
    public function test_metadata_only_records_lazy_network_failures(string $phase, int $attempts, string $errorClass): void
    {
        $bus = new CollectingAuditBus();
        $log = new TestHandler();
        $transport = new MockHttpClient(static fn () => match ($phase) {
            'dns' => new MockResponse('', ['error' => 'private-dns', 'primary_ip' => '']),
            'headers' => new MockResponse('', ['error' => 'private-headers', 'primary_ip' => '127.0.0.1']),
            'timeout' => new MockResponse(['private-body', '']),
            'body' => new MockResponse(['private-body', new TransportException('private-read')]),
            default => throw new \LogicException('Неизвестный сценарий сетевого сбоя.'),
        });
        $client = $this->factory($bus, new Logger('test', [$log]))->wrap($transport, 'test', 'metadata_only');

        try {
            $response = $client->request('POST', 'https://example.test/private-url');
            $response->getStatusCode();
            $response->getContent(false);
            self::fail('Ожидалась сетевая ошибка при чтении.');
        } catch (TransportExceptionInterface) {
        }
        unset($response);
        self::assertSame($attempts, $transport->getRequestsCount());
        self::assertCount($attempts, $bus->records);
        foreach ($bus->records as $index => $message) {
            self::assertSame($index + 1, $message->record->attemptNumber);
            self::assertSame($bus->records[0]->record->correlationId, $message->record->correlationId);
            self::assertSame($errorClass, $message->record->errorClass);
            self::assertNull($message->record->statusCode);
            self::assertNull($message->record->errorMessage);
        }
        self::assertStringNotContainsString('private-', serialize([$bus->records, $log->getRecords()]));
    }

    /** @return iterable<string, array{string, int, class-string}> */
    public static function networkFailures(): iterable
    {
        yield 'DNS retries exhausted' => ['dns', 3, TransportException::class];
        yield 'reading status' => ['headers', 1, TransportException::class];
        yield 'idle timeout' => ['timeout', 1, TimeoutException::class];
        yield 'reading body' => ['body', 1, TransportException::class];
    }

    public function test_disabled_audit_keeps_retries_without_logging_exception_text(): void
    {
        $bus = new CollectingAuditBus();
        $log = new TestHandler();
        $transport = new MockHttpClient([
            new MockResponse('', ['error' => 'private-error', 'primary_ip' => '']),
            new MockResponse('ok'),
        ]);
        $client = $this->factory($bus, new Logger('test', [$log]), false)->wrap($transport, 'test', 'metadata_only');

        self::assertSame('ok', $client->request('POST', 'https://example.test/')->getContent());
        self::assertSame(2, $transport->getRequestsCount());
        self::assertSame([], $bus->records);
        self::assertStringNotContainsString('private-', serialize($log->getRecords()));
    }

    public function test_clients_share_a_limit_even_when_audit_is_disabled(): void
    {
        $storage = new InMemoryStorage();
        $limiter = static fn () => new RateLimiterFactory([
            'id' => 'shared', 'policy' => 'sliding_window', 'limit' => 1, 'interval' => '1 minute',
        ], $storage);
        $factory = $this->factory(new CollectingAuditBus(), enabled: false);
        $transport = new MockHttpClient(new MockResponse('ok'));
        $first = $factory->wrap($transport, 'test', 'metadata_only', limiter: $limiter);
        $second = $factory->wrap($transport, 'test', 'metadata_only', limiter: $limiter);

        self::assertSame('ok', $first->request('POST', 'https://example.test/a')->getContent());
        try {
            $second->request('POST', 'https://example.test/b');
            self::fail('Второй клиент должен разделять лимит с первым.');
        } catch (RateLimitExceededException) {
            self::assertSame(1, $transport->getRequestsCount());
        }
    }

    public function test_metadata_audit_bus_failure_does_not_change_retries_or_leak_exception_text(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::exactly(2))->method('executeMessages')->willThrowException(new \RuntimeException('private-error'));
        $log = new TestHandler();
        $client = $this->factory($bus, new Logger('test', [$log]))->wrap(
            new MockHttpClient([new MockResponse('', ['http_code' => 503]), new MockResponse('ok')]),
            'test', 'metadata_only',
        );

        self::assertSame('ok', $client->request('POST', 'https://example.test/')->getContent());
        self::assertCount(2, $log->getRecords());
        self::assertStringNotContainsString('private-', serialize($log->getRecords()));
    }

    public function test_default_mode_keeps_post_retries_when_exhausted(): void
    {
        $bus = new CollectingAuditBus();
        $transport = new MockHttpClient(static fn () => new MockResponse('busy', ['http_code' => 503]));
        $client = $this->factory($bus)->wrap($transport, 'netangels');

        $response = $client->request('POST', 'https://example.test/');
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('busy', $response->getContent(false));
        self::assertSame(3, $transport->getRequestsCount());
        self::assertSame('busy', $bus->records[0]->record->responseBody);
    }

    private function factory(MessageBusInterface $bus, ?LoggerInterface $logger = null, bool $enabled = true, ?RequestSnapshotStore $store = null): AuditedHttpClientFactory
    {
        return new AuditedHttpClientFactory(
            bus: $bus,
            store: $store ?? new RequestSnapshotStore(),
            redactor: new HttpHeaderRedactor(),
            logger: $logger ?? new NullLogger(),
            maxRetries: 2,
            retryDelayMs: 0,
            retryMultiplier: 1.0,
            bodyMaxBytes: 16384,
            auditEnabled: $enabled,
        );
    }
}
