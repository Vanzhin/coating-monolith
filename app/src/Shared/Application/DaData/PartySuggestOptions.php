<?php

declare(strict_types=1);

namespace App\Shared\Application\DaData;

use App\Shared\Domain\Aggregate\Collection\StringCollection;

final readonly class PartySuggestOptions
{
    /**
     * @param array<array-key, PartyStatus>     $statuses
     * @param array<array-key, PartyBranchType> $branchTypes
     */
    public function __construct(
        public ?PartyType $type = null,
        public array $statuses = [],
        public array $branchTypes = [],
        public StringCollection $okved = new StringCollection(),
        public StringCollection $locations = new StringCollection(),
        public StringCollection $locationsBoost = new StringCollection(),
    ) {
    }
}
