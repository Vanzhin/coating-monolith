<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetWaybillForEdit;

use App\Shared\Application\Service\ServiceError;
use App\Shared\Application\Service\ServiceResultInterface;
use App\Waybills\Application\DTO\WaybillEditData;

final readonly class GetWaybillForEditResult implements ServiceResultInterface
{
    public function __construct(private WaybillEditData|ServiceError $result)
    {
    }

    public function isSuccess(): bool
    {
        return $this->result instanceof WaybillEditData;
    }

    public function getBody(): ?WaybillEditData
    {
        return $this->result instanceof WaybillEditData ? $this->result : null;
    }

    public function getError(): ?ServiceError
    {
        return $this->result instanceof ServiceError ? $this->result : null;
    }
}
