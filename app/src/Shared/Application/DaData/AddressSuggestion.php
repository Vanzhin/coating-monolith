<?php

declare(strict_types=1);

namespace App\Shared\Application\DaData;

final readonly class AddressSuggestion
{
    public function __construct(
        public string $value,
        public string $unrestrictedValue,
        public AddressData $data,
    ) {
    }
}
