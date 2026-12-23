<?php

declare(strict_types=1);

namespace App\Shared\Application\DaData;

final readonly class AddressPart
{
    public function __construct(
        public string $name,
        public ?string $type = null,
        public ?string $typeFull = null,
    ) {
    }
}
