<?php

declare(strict_types=1);

namespace App\Shared\Application\DaData;

final readonly class PartySuggestion
{
    public function __construct(
        public ?string $value = null,
        public ?string $unrestrictedValue = null,
        public ?PartyAddress $address = null,
    ) {
    }
}
