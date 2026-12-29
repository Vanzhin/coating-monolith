<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillTripInput
{
    public function __construct(
        public ?string $id,
        public \DateTimeImmutable $date,
        public WaybillLocationInput $location,
        public int $distance,
        public string $origin,
        public ?string $pairId,
        public ?\DateTimeImmutable $originalDate,
        public ?WaybillLocationInput $originalLocation,
        public ?int $originalDistance,
        public ?string $rawDate = null,
    ) {
    }
}
