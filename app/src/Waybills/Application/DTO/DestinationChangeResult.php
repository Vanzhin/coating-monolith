<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

use App\Waybills\Domain\Aggregate\Route\Location;

final readonly class DestinationChangeResult
{
    /** @param array<string, array{Location, Location}> $transitions */
    public function __construct(public string $signature, public array $transitions)
    {
    }
}
