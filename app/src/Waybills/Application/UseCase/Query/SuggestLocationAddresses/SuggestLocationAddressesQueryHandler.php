<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\SuggestLocationAddresses;

use App\Shared\Application\DaData\DaDataServiceInterface;
use App\Shared\Application\Query\QueryHandlerInterface;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;

final readonly class SuggestLocationAddressesQueryHandler implements QueryHandlerInterface
{
    private const int MAX_SUGGESTIONS = 5;

    public function __construct(private LocationAccessControl $access, private DaDataServiceInterface $daData, private AddressSuggestionMapper $mapper)
    {
    }

    /** @return list<array<string, string|float|null>>|null Null означает недоступность поставщика. */
    public function __invoke(SuggestLocationAddressesQuery $query): ?array
    {
        if (!$this->access->canSuggestAddresses()) {
            throw new ForbiddenException();
        }

        try {
            $result = $this->daData->suggestAddress($query->query, self::MAX_SUGGESTIONS);
            if (!$result->isSuccess()) {
                return null;
            }
            $items = [];
            foreach ($result->getBody() as $suggestion) {
                $items[] = $this->mapper->map($suggestion);
                if (self::MAX_SUGGESTIONS === count($items)) {
                    break;
                }
            }

            return $items;
        } catch (\Throwable) {
            return null;
        }
    }
}
