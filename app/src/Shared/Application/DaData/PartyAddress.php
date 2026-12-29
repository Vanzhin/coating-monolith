<?php

declare(strict_types=1);

namespace App\Shared\Application\DaData;

final readonly class PartyAddress
{
    public function __construct(
        public ?string $value = null,
        public ?string $unrestrictedValue = null,
        public ?AddressData $data = null,
    ) {
    }
}
