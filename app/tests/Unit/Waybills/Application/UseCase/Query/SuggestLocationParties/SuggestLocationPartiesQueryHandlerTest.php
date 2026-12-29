<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\UseCase\Query\SuggestLocationParties;

use App\Shared\Application\DaData\DaDataServiceInterface;
use App\Shared\Application\DaData\PartyAddress;
use App\Shared\Application\DaData\PartyStatus;
use App\Shared\Application\DaData\PartySuggestion;
use App\Shared\Application\DaData\PartySuggestionCollection;
use App\Shared\Application\DaData\PartySuggestOptions;
use App\Shared\Application\DaData\SuggestPartyResult;
use App\Shared\Application\Security\AccessGuard;
use App\Shared\Application\Security\AuthChecker;
use App\Shared\Application\Service\ServiceError;
use App\Shared\Domain\Security\AuthUserFetcherInterface;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\UseCase\Query\SuggestLocationAddresses\AddressSuggestionMapper;
use App\Waybills\Application\UseCase\Query\SuggestLocationParties\PartySuggestionMapper;
use App\Waybills\Application\UseCase\Query\SuggestLocationParties\SuggestLocationPartiesQuery;
use App\Waybills\Application\UseCase\Query\SuggestLocationParties\SuggestLocationPartiesQueryHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class SuggestLocationPartiesQueryHandlerTest extends TestCase
{
    public function test_denied_does_not_call_provider(): void
    {
        $port = $this->createMock(DaDataServiceInterface::class);
        $port->expects(self::never())->method('suggestParty');
        $this->expectException(ForbiddenException::class);
        ($this->handler(false, $port))(new SuggestLocationPartiesQuery('Тест'));
    }

    public function test_calls_provider_with_unchanged_query_and_only_active_filter(): void
    {
        $port = $this->createMock(DaDataServiceInterface::class);
        $port->expects(self::once())->method('suggestParty')
            ->with(' ООО Тест 123 ', 5, self::equalTo(new PartySuggestOptions(statuses: [PartyStatus::Active])))
            ->willReturn(new SuggestPartyResult(new PartySuggestionCollection(
                new PartySuggestion('Первое', address: new PartyAddress('Адрес 1')),
                new PartySuggestion('Без адреса'),
                new PartySuggestion('Второе', address: new PartyAddress('Адрес 2')),
            )));

        $items = ($this->handler(true, $port))(new SuggestLocationPartiesQuery(' ООО Тест 123 '));
        self::assertNotNull($items);
        self::assertCount(2, $items);
        self::assertSame('Адрес 1', $items[0]['label']);
        self::assertSame('Первое', $items[0]['enterprise']);
        self::assertSame('dadata', $items[0]['source']);
        self::assertSame('Второе', $items[1]['enterprise']);
    }

    public function test_empty_and_unavailable_are_distinct(): void
    {
        $port = $this->createMock(DaDataServiceInterface::class);
        $port->expects(self::exactly(2))->method('suggestParty')->willReturnOnConsecutiveCalls(
            new SuggestPartyResult(new PartySuggestionCollection()),
            new SuggestPartyResult(new ServiceError('secret')),
        );
        $handler = $this->handler(true, $port);
        self::assertSame([], $handler(new SuggestLocationPartiesQuery('Тест')));
        self::assertNull($handler(new SuggestLocationPartiesQuery('Тест')));
    }

    public function test_provider_response_is_limited_to_five_usable_parties(): void
    {
        $suggestions = [new PartySuggestion('Без адреса')];
        for ($i = 0; $i < 7; ++$i) {
            $suggestions[] = new PartySuggestion('Предприятие '.$i, address: new PartyAddress('Адрес '.$i));
        }
        $port = $this->createMock(DaDataServiceInterface::class);
        $port->expects(self::once())->method('suggestParty')
            ->with('Тест', 5, self::equalTo(new PartySuggestOptions(statuses: [PartyStatus::Active])))
            ->willReturn(new SuggestPartyResult(new PartySuggestionCollection(...$suggestions)));

        self::assertCount(5, ($this->handler(true, $port))(new SuggestLocationPartiesQuery('Тест')));
    }

    public function test_provider_throwable_returns_unavailable(): void
    {
        $port = $this->createMock(DaDataServiceInterface::class);
        $port->expects(self::once())->method('suggestParty')->willThrowException(new \Error('timeout'));
        self::assertNull(($this->handler(true, $port))(new SuggestLocationPartiesQuery('Тест')));
    }

    public function test_all_unusable_parties_give_empty_success(): void
    {
        $port = $this->createMock(DaDataServiceInterface::class);
        $port->expects(self::once())->method('suggestParty')->willReturn(new SuggestPartyResult(new PartySuggestionCollection(
            new PartySuggestion('Предприятие'),
            new PartySuggestion(' ', address: new PartyAddress('Адрес')),
        )));

        self::assertSame([], ($this->handler(true, $port))(new SuggestLocationPartiesQuery('Тест')));
    }

    private function handler(bool $authenticated, DaDataServiceInterface $port): SuggestLocationPartiesQueryHandler
    {
        $fetcher = $this->createStub(AuthUserFetcherInterface::class);
        $fetcher->method('isAuthenticated')->willReturn($authenticated);
        $checker = $this->createStub(AuthorizationCheckerInterface::class);

        return new SuggestLocationPartiesQueryHandler(new LocationAccessControl(new AccessGuard(new AuthChecker($checker)), $fetcher), $port, new PartySuggestionMapper(new AddressSuggestionMapper()));
    }
}
