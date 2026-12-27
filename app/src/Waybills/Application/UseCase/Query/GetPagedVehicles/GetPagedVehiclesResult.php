<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetPagedVehicles;

use App\Shared\Application\Service\ServiceError;
use App\Shared\Application\Service\ServiceResultInterface;
use App\Waybills\Application\DTO\PagedVehiclesDTO;

final readonly class GetPagedVehiclesResult implements ServiceResultInterface
{
    public function __construct(private PagedVehiclesDTO|ServiceError $result)
    {
    }

    public function isSuccess(): bool
    {
        return $this->result instanceof PagedVehiclesDTO;
    }

    public function getBody(): ?PagedVehiclesDTO
    {
        return $this->result instanceof PagedVehiclesDTO ? $this->result : null;
    }

    public function getError(): ?ServiceError
    {
        return $this->result instanceof ServiceError ? $this->result : null;
    }
}
