<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Application\DaData;

use App\Shared\Application\DaData\AddressData;
use App\Shared\Application\DaData\AddressPart;
use App\Shared\Application\DaData\AddressSuggestion;
use App\Shared\Application\DaData\AddressSuggestionCollection;
use App\Shared\Application\DaData\SuggestAddressResult;
use App\Shared\Application\Service\ServiceError;
use App\Shared\Application\Service\ServiceResultInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SuggestAddressResultTest extends TestCase
{
    public function test_success_exposes_typed_suggestions(): void
    {
        $body = new AddressSuggestionCollection(new AddressSuggestion(
            'ул Примерная, д 2А',
            'г Тестоград, ул Примерная, д 2А',
            new AddressData(house: new AddressPart('2А', 'д', 'дом')),
        ));
        $result = new SuggestAddressResult($body);

        self::assertResult($result, $body, null);
        self::assertSame('2А', $result->getBody()?->first()?->data->house?->name);
    }

    public function test_no_matches_is_a_success_with_an_empty_collection(): void
    {
        $body = new AddressSuggestionCollection();

        self::assertResult(new SuggestAddressResult($body), $body, null);
    }

    #[DataProvider('failures')]
    public function test_failure_has_no_body(string $message, ?int $code): void
    {
        $error = null === $code ? new ServiceError($message) : new ServiceError($message, $code);
        $result = new SuggestAddressResult($error);

        self::assertResult($result, null, $error);
        self::assertSame($message, $error->message);
        self::assertSame($code, $error->code);
    }

    /** @return iterable<string, array{string, ?int}> */
    public static function failures(): iterable
    {
        yield 'HTTP 429' => ['Превышен лимит запросов к DaData.', 429];
        yield 'тайм-аут' => ['Не удалось получить ответ DaData.', null];
        yield 'внутренний сбой' => ['Внутренняя ошибка сервиса DaData.', null];
    }

    private static function assertResult(ServiceResultInterface $result, ?AddressSuggestionCollection $body, ?ServiceError $error): void
    {
        self::assertSame(null === $error, $result->isSuccess());
        self::assertSame($body, $result->getBody());
        self::assertSame($error, $result->getError());
    }
}
