<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Command\ApproveWaybill;

use App\Shared\Application\Service\ServiceError;
use App\Shared\Application\Service\ServiceResultInterface;
use App\Waybills\Application\DTO\WaybillOperationDTO;

final readonly class ApproveWaybillResult implements ServiceResultInterface
{
    public function __construct(private WaybillOperationDTO|ServiceError $result)
    {
    }

    public function isSuccess(): bool
    {
        return $this->result instanceof WaybillOperationDTO;
    }

    public function getBody(): ?WaybillOperationDTO
    {
        return $this->result instanceof WaybillOperationDTO ? $this->result : null;
    }

    public function getError(): ?ServiceError
    {
        return $this->result instanceof ServiceError ? $this->result : null;
    }
}
