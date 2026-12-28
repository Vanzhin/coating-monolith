<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillFuelInput
{
    /** @param list<WaybillRefuelingInput> $legacyEntries */
    public function __construct(
        public int|float|string|null $remaining,
        public string $type,
        public bool $legacyRefuelingsPresent = true,
        public string $legacyTotal = '0',
        public array $legacyEntries = [],
    ) {
    }
}
