<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\DaData;

use App\Shared\Application\DaData\PartyBranchType;
use App\Shared\Application\DaData\PartyStatus;
use App\Shared\Application\DaData\PartySuggestOptions;
use App\Shared\Application\DaData\PartyType;
use App\Shared\Application\DaData\SuggestPartyResult;
use App\Shared\Domain\Aggregate\Collection\StringCollection;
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

final class DaDataPartyServiceTest extends TestCase
{
    private const string BASE_URI = 'https://suggestions.dadata.ru/suggestions/api/4_1/rs/';

    public function test_request_without_filters_preserves_query_and_returns_the_enterprise(): void
    {
        $response = new MockResponse('{"suggestions":[{"value":"ООО Пример","data":{"address":{"value":"Тестоград","data":{"city":"Тестоград"}}}}]}');
        $transport = new MockHttpClient($response);
        $query = '  ООО  Пример  ';
        $result = $this->service($transport)->suggestParty($query);

        self::assertTrue($result->isSuccess());
        self::assertNull($result->getError());
        $party = $result->getBody()?->first();
        self::assertNotNull($party);
        self::assertSame('ООО Пример', $party->value);
        self::assertSame('Тестоград', $party->address?->data?->city?->name);
        self::assertSame(1, $transport->getRequestsCount());
        self::assertRequest($response, ['query' => $query, 'count' => 10]);
    }

    public function test_empty_options_do_not_add_filters_or_trigger_an_unfiltered_retry(): void
    {
        $response = new MockResponse('{"suggestions":[]}');
        $transport = new MockHttpClient($response);
        $result = $this->service($transport)->suggestParty('Пример', options: new PartySuggestOptions());

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getBody()?->isEmpty());
        self::assertNull($result->getError());
        self::assertSame(1, $transport->getRequestsCount());
        self::assertRequest($response, ['query' => 'Пример', 'count' => 10]);
    }

    public function test_all_filters_are_serialized_as_dadata_party_parameters(): void
    {
        $response = new MockResponse('{"suggestions":[]}');
        $transport = new MockHttpClient($response);
        $options = new PartySuggestOptions(
            type: PartyType::Legal,
            statuses: [PartyStatus::Active, PartyStatus::Liquidating, PartyStatus::Liquidated, PartyStatus::Reorganizing, PartyStatus::Bankrupt],
            branchTypes: [PartyBranchType::Main, PartyBranchType::Branch],
            okved: new StringCollection('01.11', '62.01'),
            locations: new StringCollection('7700000000000', '7800000000000'),
            locationsBoost: new StringCollection('5000000000000', '6600000000000'),
        );
        $result = $this->service($transport)->suggestParty('Пример', 20, $options);

        self::assertTrue($result->isSuccess());
        self::assertRequest($response, [
            'query' => 'Пример',
            'count' => 20,
            'type' => 'LEGAL',
            'status' => ['ACTIVE', 'LIQUIDATING', 'LIQUIDATED', 'REORGANIZING', 'BANKRUPT'],
            'branch_type' => ['MAIN', 'BRANCH'],
            'okved' => ['01.11', '62.01'],
            'locations' => [['kladr_id' => '7700000000000'], ['kladr_id' => '7800000000000']],
            'locations_boost' => [['kladr_id' => '5000000000000'], ['kladr_id' => '6600000000000']],
        ]);
    }

    /** @param array<string, mixed> $filter */
    #[DataProvider('individualFilters')]
    public function test_each_filter_can_be_used_on_its_own(PartySuggestOptions $options, array $filter): void
    {
        $response = new MockResponse('{"suggestions":[]}');
        $result = $this->service(new MockHttpClient($response))->suggestParty('Я', 1, $options);

        self::assertTrue($result->isSuccess());
        self::assertRequest($response, ['query' => 'Я', 'count' => 1] + $filter);
    }

    /** @return iterable<string, array{PartySuggestOptions, array<string, mixed>}> */
    public static function individualFilters(): iterable
    {
        yield 'individual' => [new PartySuggestOptions(type: PartyType::Individual), ['type' => 'INDIVIDUAL']];
        yield 'active status' => [new PartySuggestOptions(statuses: [PartyStatus::Active]), ['status' => ['ACTIVE']]];
        yield 'branch' => [new PartySuggestOptions(branchTypes: [PartyBranchType::Branch]), ['branch_type' => ['BRANCH']]];
        yield 'okved' => [new PartySuggestOptions(okved: new StringCollection('62.01')), ['okved' => ['62.01']]];
        yield 'locations' => [new PartySuggestOptions(locations: new StringCollection('7700000000000')), ['locations' => [['kladr_id' => '7700000000000']]]];
        yield 'locations boost' => [new PartySuggestOptions(locationsBoost: new StringCollection('7800000000000')), ['locations_boost' => [['kladr_id' => '7800000000000']]]];
    }

    public function test_maximum_query_and_ten_location_conditions_are_accepted(): void
    {
        $response = new MockResponse('{"suggestions":[]}');
        $transport = new MockHttpClient($response);
        $codes = array_map(static fn (int $number): string => sprintf('%013d', $number), range(1, 10));
        $options = new PartySuggestOptions(locations: new StringCollection(...$codes), locationsBoost: new StringCollection(...$codes));
        $query = str_repeat('Я', 300);

        self::assertTrue($this->service($transport)->suggestParty($query, 20, $options)->isSuccess());
        $expectedLocations = array_map(static fn (string $code): array => ['kladr_id' => $code], $codes);
        self::assertRequest($response, ['query' => $query, 'count' => 20, 'locations' => $expectedLocations, 'locations_boost' => $expectedLocations]);
    }

    public function test_filter_keys_are_normalized_to_json_lists(): void
    {
        $response = new MockResponse('{"suggestions":[]}');
        $options = new PartySuggestOptions(
            statuses: [4 => PartyStatus::Active],
            branchTypes: [8 => PartyBranchType::Branch],
            okved: new StringCollection(...['code' => '62.01']),
            locations: new StringCollection(...['city' => '7700000000000']),
            locationsBoost: new StringCollection(...['region' => '7800000000000']),
        );

        self::assertTrue($this->service(new MockHttpClient($response))->suggestParty('Пример', options: $options)->isSuccess());
        self::assertRequest($response, [
            'query' => 'Пример', 'count' => 10, 'status' => ['ACTIVE'], 'branch_type' => ['BRANCH'],
            'okved' => ['62.01'], 'locations' => [['kladr_id' => '7700000000000']],
            'locations_boost' => [['kladr_id' => '7800000000000']],
        ]);
    }

    #[DataProvider('invalidFilterValues')]
    public function test_invalid_filter_types_are_rejected_before_http(mixed $invalid): void
    {
        foreach ([new PartySuggestOptions(statuses: [$invalid]), new PartySuggestOptions(branchTypes: [$invalid])] as $options) {
            $transport = new MockHttpClient();
            self::assertFailure($this->service($transport)->suggestParty('Пример', options: $options), 'Некорректные параметры запроса к DaData.');
            self::assertSame(0, $transport->getRequestsCount());
        }
    }

    /** @return iterable<array{mixed}> */
    public static function invalidFilterValues(): iterable
    {
        yield ['ACTIVE'];
    }

    #[DataProvider('invalidParameters')]
    public function test_invalid_query_and_count_do_not_reach_the_client(string $query, int $count): void
    {
        $transport = new MockHttpClient();
        self::assertFailure($this->service($transport)->suggestParty($query, $count), 'Некорректные параметры запроса к DaData.');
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
        yield 'negative count' => ['Я', -1];
        yield 'count above limit' => ['Я', 21];
    }

    #[DataProvider('excessiveLocations')]
    public function test_more_than_ten_location_conditions_are_rejected(PartySuggestOptions $options): void
    {
        $transport = new MockHttpClient();
        $result = $this->service($transport)->suggestParty('Пример', options: $options);

        self::assertFalse($result->isSuccess());
        self::assertNull($result->getBody());
        self::assertNotNull($result->getError());
        self::assertSame(0, $transport->getRequestsCount());
    }

    /** @return iterable<string, array{PartySuggestOptions}> */
    public static function excessiveLocations(): iterable
    {
        $codes = new StringCollection(...array_fill(0, 11, '7700000000000'));
        yield 'locations' => [new PartySuggestOptions(locations: $codes)];
        yield 'locations boost' => [new PartySuggestOptions(locationsBoost: $codes)];
    }

    public function test_missing_token_prevents_http_request(): void
    {
        $transport = new MockHttpClient();
        self::assertFailure($this->service($transport, tokenConfigured: false)->suggestParty('Я'), 'Ключ DaData не настроен.');
        self::assertSame(0, $transport->getRequestsCount());
    }

    #[DataProvider('httpFailures')]
    public function test_http_errors_are_safe_and_use_existing_retry_policy(int $status, string $message, int $attempts): void
    {
        $transport = new MockHttpClient(static fn () => new MockResponse('private-response', ['http_code' => $status]));
        $result = $this->service($transport)->suggestParty('private-query');
        self::assertFailure($result, $message, $status);
        self::assertSame($attempts, $transport->getRequestsCount());
        self::assertStringNotContainsString('private-', serialize($result));
    }

    /** @return iterable<int, array{int, string, int}> */
    public static function httpFailures(): iterable
    {
        yield [400, 'DaData отклонила запрос.', 1];
        yield [401, 'DaData не приняла авторизацию.', 1];
        yield [403, 'DaData отклонила доступ.', 1];
        yield [429, 'Превышен лимит запросов к DaData.', 3];
        yield [503, 'Неожиданный ответ DaData.', 3];
    }

    public function test_successful_retry_keeps_filters_and_returns_only_final_result(): void
    {
        $first = new MockResponse('busy', ['http_code' => 503]);
        $second = new MockResponse('{"suggestions":[{"value":"ИП Примеров"}]}');
        $transport = new MockHttpClient([$first, $second]);
        $result = $this->service($transport)->suggestParty('Пример', options: new PartySuggestOptions(statuses: [PartyStatus::Active]));

        self::assertTrue($result->isSuccess());
        self::assertSame('ИП Примеров', $result->getBody()?->first()?->value);
        self::assertSame(2, $transport->getRequestsCount());
        self::assertRequest($first, ['query' => 'Пример', 'count' => 10, 'status' => ['ACTIVE']]);
        self::assertRequest($second, ['query' => 'Пример', 'count' => 10, 'status' => ['ACTIVE']]);
    }

    public function test_invalid_json_envelope_and_excess_results_are_errors_not_empty_successes(): void
    {
        foreach (['{', '[]', 'null', '{"suggestions":{}}', '{"suggestions":[{"data":{"address":[]}}]}', '{"suggestions":[{},{}]}'] as $body) {
            $transport = new MockHttpClient(new MockResponse($body));
            self::assertFailure($this->service($transport)->suggestParty('Я', 1), 'Некорректный формат ответа DaData.');
            self::assertSame(1, $transport->getRequestsCount());
        }
    }

    public function test_timeout_and_transport_errors_do_not_leak_private_details(): void
    {
        foreach ([
            new MockHttpClient(static fn () => throw new TransportException('private-timeout')),
            new MockHttpClient(new MockResponse(['private-body', new TransportException('private-stream')])),
        ] as $transport) {
            $result = $this->service($transport)->suggestParty('private-query');
            self::assertFailure($result, 'Не удалось получить ответ DaData.');
            self::assertStringNotContainsString('private-', serialize($result));
        }
    }

    public function test_local_limiter_errors_are_not_reported_as_network_errors(): void
    {
        $limit = new RateLimitExceededException(new RateLimit(0, new \DateTimeImmutable(), false, 30));
        $transport = new MockHttpClient(static fn () => throw $limit);
        self::assertFailure($this->service($transport)->suggestParty('Я'), 'Превышен локальный лимит запросов к DaData.');
        self::assertSame(0, $transport->getRequestsCount());

        $transport = new MockHttpClient(static fn () => throw new RateLimiterUnavailableException('private-storage'));
        self::assertFailure($this->service($transport)->suggestParty('Я'), 'Недоступен лимитер запросов к DaData.');
        self::assertSame(0, $transport->getRequestsCount());
    }

    public function test_internal_error_log_and_audit_do_not_expose_query_response_or_token(): void
    {
        $log = new TestHandler();
        $transport = new MockHttpClient(static fn () => throw new \RuntimeException('private-exception'));
        $result = $this->service($transport, new Logger('test', [$log]))->suggestParty('private-query');
        self::assertFailure($result, 'Внутренняя ошибка сервиса DaData.');
        self::assertCount(1, $log->getRecords());
        self::assertSame(['operation' => 'suggestParty', 'errorClass' => \RuntimeException::class], $log->getRecords()[0]->context);
        self::assertStringNotContainsString('private-', serialize([$result, $log->getRecords()]));

        $audit = new CollectingAuditBus();
        $transport = new MockHttpClient(new MockResponse('{"suggestions":[{"value":"private-response"}]}'));
        self::assertTrue($this->service($transport, audit: $audit)->suggestParty('private-query')->isSuccess());
        self::assertNotEmpty($audit->records);
        $records = serialize($audit->records);
        self::assertStringNotContainsString('private-query', $records);
        self::assertStringNotContainsString('private-response', $records);
        self::assertStringNotContainsString('synthetic-key', $records);
    }

    private function service(MockHttpClient $transport, ?LoggerInterface $logger = null, bool $tokenConfigured = true, ?CollectingAuditBus $audit = null): DaDataService
    {
        $scoped = ScopingHttpClient::forBaseUri($transport, self::BASE_URI, [
            'headers' => ['Authorization' => 'Token synthetic-key', 'Accept' => 'application/json'],
            'max_redirects' => 0,
        ]);
        $factory = new AuditedHttpClientFactory(
            $audit ?? new CollectingAuditBus(), new RequestSnapshotStore(), new HttpHeaderRedactor(), new NullLogger(),
            maxRetries: 2, retryDelayMs: 0, retryMultiplier: 2.0, bodyMaxBytes: 16384, auditEnabled: true,
        );
        $addressDataMapper = new AddressDataMapper();

        return new DaDataService(
            $factory->wrap($scoped, 'dadata', 'metadata_only'),
            new AddressSuggestionMapper($addressDataMapper),
            $tokenConfigured,
            $logger ?? new NullLogger(),
            new PartySuggestionMapper($addressDataMapper),
        );
    }

    /** @param array<string, mixed> $payload */
    private static function assertRequest(MockResponse $response, array $payload): void
    {
        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame(self::BASE_URI.'suggest/party', $response->getRequestUrl());
        $options = $response->getRequestOptions();
        self::assertContains('Authorization: Token synthetic-key', $options['headers']);
        self::assertContains('Accept: application/json', $options['headers']);
        self::assertContains('Content-Type: application/json', $options['headers']);
        self::assertEquals($payload, json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR));
    }

    private static function assertFailure(SuggestPartyResult $result, string $message, ?int $code = null): void
    {
        self::assertFalse($result->isSuccess());
        self::assertNull($result->getBody());
        $error = $result->getError();
        self::assertNotNull($error);
        self::assertSame($message, $error->message);
        self::assertSame($code, $error->code);
    }
}
