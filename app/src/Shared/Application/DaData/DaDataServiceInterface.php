<?php

declare(strict_types=1);

namespace App\Shared\Application\DaData;

interface DaDataServiceInterface
{
    /** Для уточнения выбранной подсказки передать её unrestrictedValue и count=1. */
    public function suggestAddress(string $query, int $count = 10): SuggestAddressResult;

    public function suggestParty(string $query, int $count = 10, ?PartySuggestOptions $options = null): SuggestPartyResult;
}
