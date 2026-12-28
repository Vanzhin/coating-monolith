<?php

declare(strict_types=1);

namespace App\Waybills\Application\DTO;

final readonly class WaybillOperationDTO
{
    public function __construct(public string $id, public ?bool $approved = null)
    {
    }
}
