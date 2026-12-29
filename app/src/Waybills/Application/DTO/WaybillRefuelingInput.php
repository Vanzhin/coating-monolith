<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillRefuelingInput
{
    public function __construct(
        public ?string $id,
        public \DateTimeImmutable $date,
        public string $fuelType,
        public string $quantity,
        public ?string $rawDate = null,
    ) {
    }
}
