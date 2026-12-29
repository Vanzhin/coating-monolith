<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillPeriodInput
{
    public function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public ?string $rawFrom = null,
        public ?string $rawTo = null,
    ) {
    }
}
