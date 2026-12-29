<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\DaData;

use App\Shared\Application\DaData\DaDataServiceInterface;
use App\Shared\Application\DaData\SuggestAddressResult;
use App\Shared\Infrastructure\DaData\AddressDataMapper;
use App\Shared\Infrastructure\DaData\AddressSuggestionMapper;
use App\Shared\Infrastructure\DaData\DaDataService;
use App\Shared\Infrastructure\DaData\PartySuggestionMapper;
use App\Shared\Infrastructure\Http\Audit\RequestSnapshotStore;
use App\Shared\Infrastructure\Http\AuditedHttpClientFactory;
use App\Shared\Infrastructure\Http\HttpHeaderRedactor;
use App\Shared\Infrastructure\Http\RateLimiterUnavailableException;
use App\Tests\Support\CollectingAuditBus;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Component\RateLimiter\RateLimit;

final class DaDataServiceTest extends TestCase
{
    private const string BASE_URI = 'https://suggestions.dadata.ru/suggestions/api/4_1/rs/';

    public function test_public_service_returns_coordinates_with_one_request(): void
    {
        $transport = new MockHttpClient(new MockResponse('{"suggestions":[{"value":"Тестоград, Примерная","unrestricted_value":"Тестоград, Примерная","data":{"city":"Тестоград","street":"Примерная","geo_lat":"56.8","geo_lon":"60.6"}}]}'));
        $service = $this->service($transport);
        self::assertInstanceOf(DaDataServiceInterface::class, $service);

        $result = $service->suggestAddress('Тестоград Примерная');
        self::assertTrue($result->isSuccess());
        $address = $result->getBody()?->first()?->data;
        self::assertNotNull($address);
        self::assertSame(56.8, $address->latitude);
        self::assertSame(60.6, $address->longitude);
        self::assertNull($address->house);
        self::assertSame(1, $transport->getRequestsCount());
    }

    public function test_search_and_explicit_details_request_preserve_the_input_and_use_the_same_endpoint(): void
    {
        $search = new MockResponse(self::fixture('full'));
        $details = new MockResponse(self::fixture('details'));
        $transport = new MockHttpClient([$search, $details]);
        $service = $this->service($transport);

        $query = '  Тестоград  Примерная 2А ';
        $result = $service->suggestAddress($query);
        self::assertTrue($result->isSuccess());
        self::assertNull($result->getError());
        self::assertSame(1, $transport->getRequestsCount());
        self::assertRequest($search, $query, 10);

        $selected = $result->getBody()?->first();
        self::assertNotNull($selected);
        self::assertNotSame($selected->value, $selected->unrestrictedValue);
        $result = $service->suggestAddress($selected->unrestrictedValue, 1);
        self::assertTrue($result->isSuccess());
        self::assertSame('Первый', $result->getBody()?->first()?->data->planningStructure?->name);
        self::assertSame(2, $transport->getRequestsCount());
        self::assertRequest($details, $selected->unrestrictedValue, 1);
    }

    public function test_maximum_length_and_count_are_accepted_and_empty_results_are_not_cached(): void
    {
        $query = str_repeat('Я', 300);
        $first = new MockResponse(self::fixture('empty'));
        $second = new MockResponse(self::fixture('partial'));
        $transport = new MockHttpClient([$first, $second]);
        $service = $this->service($transport);

        $result = $service->suggestAddress($query, 20);
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getBody()?->isEmpty());
        self::assertNull($result->getError());
        self::assertRequest($first, $query, 20);
        self::assertSame(2, $service->suggestAddress($query, 20)->getBody()?->count());
        self::assertSame(2, $transport->getRequestsCount());
    }

    #[DataProvider('invalidParameters')]
    public function test_invalid_parameters_do_not_reach_the_client(string $query, int $count): void
    {
        $transport = new MockHttpClient();
        $result = $this->service($transport)->suggestAddress($query, $count);

        self::assertFailure($result, 'Некорректные параметры запроса к DaData.');
        self::assertSame(0, $transport->getRequestsCount());
    }

    /** @return iterable<string, array{string, int}> */
    public static function invalidParameters(): iterable
    {
        yield 'empty' => ['', 1];
        yield 'whitespace' => [" \n\t\u{00a0}", 10];
        yield 'invalid UTF-8' => ["abc\xff", 10];
        yield 'too long' => [str_repeat('Я', 301), 10];
        yield 'count zero' => ['Я', 0];
        yield 'count above limit' => ['Я', 21];
    }

    public function test_missing_token_prevents_http_request(): void
    {
        $transport = new MockHttpClient();
        $result = $this->service($transport, tokenConfigured: false)->suggestAddress('Я');

        self::assertFailure($result, 'Ключ DaData не настроен.');
        self::assertSame(0, $transport->getRequestsCount());
    }

    #[DataProvider('httpFailures')]
    public function test_final_http_error_has_safe_message_and_status(int $status, string $message, int $attempts): void
    {
        $transport = new MockHttpClient(static fn () => new MockResponse('private-response', ['http_code' => $status]));
        $result = $this->service($transport)->suggestAddress('private-query');

        self::assertFailure($result, $message, $status);
        self::assertSame($attempts, $transport->getRequestsCount());
    }

    /** @return iterable<int, array{int, string, int}> */
    public static function httpFailures(): iterable
    {
        yield [204, 'Неожиданный ответ DaData.', 1];
        yield [307, 'Неожиданный ответ DaData.', 1];
        yield [400, 'DaData отклонила запрос.', 1];
        yield [401, 'DaData не приняла авторизацию.', 1];
        yield [403, 'DaData отклонила доступ.', 1];
        yield [413, 'DaData отклонила запрос.', 1];
        yield [429, 'Превышен лимит запросов к DaData.', 3];
        yield [500, 'Неожиданный ответ DaData.', 1];
        yield [503, 'Неожиданный ответ DaData.', 3];
    }

    public function test_successful_retry_returns_only_the_final_result(): void
    {
        $transport = new MockHttpClient([
            new MockResponse('busy', ['http_code' => 503]),
            new MockResponse(self::fixture('foreign')),
        ]);
        $result = $this->service($transport)->suggestAddress('Макетбург');

        self::assertTrue($result->isSuccess());
        self::assertNull($result->getError());
        self::assertSame('Макетбург', $result->getBody()?->first()?->data->city?->name);
        self::assertSame(2, $transport->getRequestsCount());
    }

    public function test_invalid_json_root_item_or_count_is_not_reported_as_no_matches(): void
    {
        foreach (['{', '[]', 'null', '{"suggestions":{}}', self::fixture('invalid')] as $body) {
            $transport = new MockHttpClient(new MockResponse($body));
            $result = $this->service($transport)->suggestAddress('Я');

            self::assertFailure($result, 'Некорректный формат ответа DaData.');
            self::assertSame(1, $transport->getRequestsCount());
        }

        $transport = new MockHttpClient(new MockResponse(self::fixture('partial')));
        self::assertFailure($this->service($transport)->suggestAddress('Я', 1), 'Некорректный формат ответа DaData.');
        self::assertSame(1, $transport->getRequestsCount());
    }

    public function test_transport_failures_during_request_status_and_body_return_an_error_without_code(): void
    {
        $transports = [
            new MockHttpClient(static fn () => throw new TransportException('private-request')),
            new MockHttpClient(static fn () => new MockResponse('', ['error' => 'private-dns', 'primary_ip' => ''])),
            new MockHttpClient(new MockResponse('', ['error' => 'private-headers', 'primary_ip' => '127.0.0.1'])),
            new MockHttpClient(new MockResponse(['private-body', ''])),
            new MockHttpClient(new MockResponse(['private-body', new TransportException('private-stream')])),
        ];
        foreach ($transports as $transport) {
            $result = $this->service($transport)->suggestAddress('private-query');
            self::assertFailure($result, 'Не удалось получить ответ DaData.');
        }
    }

    public function test_local_limiter_can_reject_the_first_request_or_a_retry(): void
    {
        $limit = new RateLimitExceededException(new RateLimit(0, new \DateTimeImmutable(), false, 30));
        $blocked = static fn () => throw $limit;
        $transport = new MockHttpClient($blocked);
        $result = $this->service($transport)->suggestAddress('Я');
        self::assertFailure($result, 'Превышен локальный лимит запросов к DaData.');
        self::assertSame(0, $transport->getRequestsCount());

        $transport = new MockHttpClient([new MockResponse('', ['http_code' => 503]), $blocked]);
        $result = $this->service($transport)->suggestAddress('Я');
        self::assertFailure($result, 'Превышен локальный лимит запросов к DaData.');
        self::assertSame(1, $transport->getRequestsCount());
    }

    public function test_limiter_storage_failure_is_not_a_network_error(): void
    {
        $transport = new MockHttpClient(static fn () => throw new RateLimiterUnavailableException('private-storage'));
        $result = $this->service($transport)->suggestAddress('Я');

        self::assertFailure($result, 'Недоступен лимитер запросов к DaData.');
        self::assertSame(0, $transport->getRequestsCount());
    }

    public function test_unexpected_failures_are_reported_once_without_sensitive_data(): void
    {
        foreach ([new \RuntimeException('private-exception'), new \Error('private-error')] as $failure) {
            $log = new TestHandler();
            $calls = 0;
            $transport = new MockHttpClient(static function () use (&$calls, $failure): never {
                ++$calls;
                throw $failure;
            });
            $result = $this->service($transport, new Logger('test', [$log]))->suggestAddress('private-query');

            self::assertFailure($result, 'Внутренняя ошибка сервиса DaData.');
            self::assertSame(1, $calls);
            self::assertCount(1, $log->getRecords());
            self::assertSame(['operation' => 'suggestAddress', 'errorClass' => $failure::class], $log->getRecords()[0]->context);
            self::assertStringNotContainsString('private-', serialize([$result, $log->getRecords()]));
        }
    }

    public function test_broken_logger_does_not_prevent_returning_an_internal_error(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->willThrowException(new \RuntimeException('private-logger'));
        $transport = new MockHttpClient(static fn () => throw new \Error('private-error'));

        self::assertFailure($this->service($transport, $logger)->suggestAddress('Я'), 'Внутренняя ошибка сервиса DaData.');
    }

    private function service(MockHttpClient $transport, ?LoggerInterface $logger = null, bool $tokenConfigured = true): DaDataService
    {
        $scoped = ScopingHttpClient::forBaseUri($transport, self::BASE_URI, [
            'headers' => ['Authorization' => 'Token synthetic-key', 'Accept' => 'application/json'],
            'max_redirects' => 0,
        ]);
        $factory = new AuditedHttpClientFactory(
            new CollectingAuditBus(), new RequestSnapshotStore(), new HttpHeaderRedactor(), new NullLogger(),
            maxRetries: 2, retryDelayMs: 0, retryMultiplier: 2.0, bodyMaxBytes: 16384, auditEnabled: true,
        );

        return new DaDataService(
            $factory->wrap($scoped, 'dadata', 'metadata_only'),
            new AddressSuggestionMapper(new AddressDataMapper()),
            $tokenConfigured,
            $logger ?? new NullLogger(),
            new PartySuggestionMapper(new AddressDataMapper()),
        );
    }

    private static function assertRequest(MockResponse $response, string $query, int $count): void
    {
        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame(self::BASE_URI.'suggest/address', $response->getRequestUrl());
        $options = $response->getRequestOptions();
        self::assertContains('Authorization: Token synthetic-key', $options['headers']);
        self::assertContains('Accept: application/json', $options['headers']);
        self::assertContains('Content-Type: application/json', $options['headers']);
        self::assertSame([
            'query' => $query,
            'count' => $count,
            'locations' => [['country' => '*']],
        ], json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR));
    }

    private static function assertFailure(SuggestAddressResult $result, string $message, ?int $code = null): void
    {
        self::assertFalse($result->isSuccess());
        self::assertNull($result->getBody());
        $error = $result->getError();
        self::assertNotNull($error);
        self::assertSame($message, $error->message);
        self::assertSame($code, $error->code);
    }

    private static function fixture(string $name): string
    {
        $body = file_get_contents(__DIR__.'/Fixtures/'.$name.'.json');
        self::assertNotFalse($body);

        return $body;
    }
}
