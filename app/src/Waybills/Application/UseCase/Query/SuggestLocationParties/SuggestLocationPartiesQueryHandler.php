<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\SuggestLocationParties;

use App\Shared\Application\DaData\DaDataServiceInterface;
use App\Shared\Application\DaData\PartyStatus;
use App\Shared\Application\DaData\PartySuggestOptions;
use App\Shared\Application\Query\QueryHandlerInterface;
use App\Shared\Infrastructure\Exception\ForbiddenException;
use App\Waybills\Application\Service\AccessControl\LocationAccessControl;

final readonly class SuggestLocationPartiesQueryHandler implements QueryHandlerInterface
{
    private const int MAX_SUGGESTIONS = 5;

    public function __construct(private LocationAccessControl $access, private DaDataServiceInterface $daData, private PartySuggestionMapper $mapper)
    {
    }

    /** @return list<array<string, string|float|null>>|null Null означает недоступность поставщика. */
    public function __invoke(SuggestLocationPartiesQuery $query): ?array
    {
        if (!$this->access->canSuggestAddresses()) {
            throw new ForbiddenException();
        }

        try {
            $result = $this->daData->suggestParty($query->query, self::MAX_SUGGESTIONS, new PartySuggestOptions(statuses: [PartyStatus::Active]));
            if (!$result->isSuccess()) {
                return null;
            }
            $items = [];
            foreach ($result->getBody() as $suggestion) {
                $item = $this->mapper->map($suggestion);
                if (null !== $item) {
                    $items[] = $item;
                    if (self::MAX_SUGGESTIONS === count($items)) {
                        break;
                    }
                }
            }

            return $items;
        } catch (\Throwable) {
            return null;
        }
    }
}
