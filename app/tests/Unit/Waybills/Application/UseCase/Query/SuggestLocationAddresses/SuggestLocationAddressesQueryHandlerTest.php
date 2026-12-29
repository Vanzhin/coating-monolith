<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Application\UseCase\Query\SuggestLocationAddresses;

use App\Shared\Application\DaData\AddressData;
use App\Shared\Application\DaData\AddressSuggestion;
use App\Shared\Application\DaData\AddressSuggestionCollection;
use App\Shared\Application\DaData\DaDataServiceInterface;
use App\Shared\Application\DaData\SuggestAddressResult;
use App\Shared\Application\Security\AccessGuard;
use App\Shared\Application\Security\AuthChecker;
use App\Shared\Application\Service\ServiceError;
use App\Shared\Domain\Security\AuthUserFetcherInterface;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;
use App\Waybills\Application\UseCase\Query\SuggestLocationAddresses\AddressSuggestionMapper;
use App\Waybills\Application\UseCase\Query\SuggestLocationAddresses\SuggestLocationAddressesQuery;
use App\Waybills\Application\UseCase\Query\SuggestLocationAddresses\SuggestLocationAddressesQueryHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class SuggestLocationAddressesQueryHandlerTest extends TestCase
{
    public function test_denied_does_not_call_provider(): void
    {
        $port = $this->createMock(DaDataServiceInterface::class);
        $port->expects(self::never())->method('suggestAddress');
        $this->expectException(ForbiddenException::class);
        ($this->handler(false, $port))(new SuggestLocationAddressesQuery('Тест'));
    }

    public function test_empty_and_unavailable_are_distinct(): void
    {
        $port = $this->createMock(DaDataServiceInterface::class);
        $port->expects(self::exactly(2))->method('suggestAddress')->with('Тест', 5)->willReturnOnConsecutiveCalls(new SuggestAddressResult(new AddressSuggestionCollection()), new SuggestAddressResult(new ServiceError('secret')));
        $handler = $this->handler(true, $port);
        self::assertSame([], $handler(new SuggestLocationAddressesQuery('Тест')));
        self::assertNull($handler(new SuggestLocationAddressesQuery('Тест')));
    }

    public function test_collection_is_mapped(): void
    {
        $port = $this->createMock(DaDataServiceInterface::class);
        $port->expects(self::once())->method('suggestAddress')->with('Тест', 5)->willReturn(new SuggestAddressResult(new AddressSuggestionCollection(new AddressSuggestion('Метка', '', new AddressData()))));
        $items = ($this->handler(true, $port))(new SuggestLocationAddressesQuery('Тест'));
        self::assertSame('Метка', $items[0]['label']);
        self::assertSame('dadata', $items[0]['source']);
    }

    public function test_provider_response_is_limited_to_five_addresses(): void
    {
        $suggestions = [];
        for ($i = 0; $i < 7; ++$i) {
            $suggestions[] = new AddressSuggestion('Адрес '.$i, '', new AddressData());
        }
        $port = $this->createMock(DaDataServiceInterface::class);
        $port->expects(self::once())->method('suggestAddress')->with('Тест', 5)->willReturn(new SuggestAddressResult(new AddressSuggestionCollection(...$suggestions)));

        self::assertCount(5, ($this->handler(true, $port))(new SuggestLocationAddressesQuery('Тест')));
    }

    private function handler(bool $authenticated, DaDataServiceInterface $port): SuggestLocationAddressesQueryHandler
    {
        $fetcher = $this->createStub(AuthUserFetcherInterface::class);
        $fetcher->method('isAuthenticated')->willReturn($authenticated);
        $checker = $this->createStub(AuthorizationCheckerInterface::class);

        return new SuggestLocationAddressesQueryHandler(new LocationAccessControl(new AccessGuard(new AuthChecker($checker)), $fetcher), $port, new AddressSuggestionMapper());
    }
}
