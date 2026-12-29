<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetWaybillForEdit;

use App\Shared\Application\Service\ServiceError;
use App\Shared\Application\Service\ServiceResultInterface;
use App\Waybills\Application\DTO\WaybillDTO;

final readonly class GetWaybillForEditResult implements ServiceResultInterface
{
    public function __construct(private WaybillDTO|ServiceError $result)
    {
    }

    public function isSuccess(): bool
    {
        return $this->result instanceof WaybillDTO;
    }

    public function getBody(): ?WaybillDTO
    {
        return $this->result instanceof WaybillDTO ? $this->result : null;
    }

    public function getError(): ?ServiceError
    {
        return $this->result instanceof ServiceError ? $this->result : null;
    }
}
