<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillPreviewTripDTO
{
    public function __construct(
        public string $id,
        public \DateTimeImmutable $date,
        public LocationViewDTO $location,
        public int $distance,
        public string $origin,
        public ?string $locationProof,
    ) {
    }
}
