<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\PreviewWaybillRoute;

use App\Shared\Application\Service\ServiceError;
use App\Shared\Application\Service\ServiceResultInterface;
use App\Waybills\Application\DTO\WaybillRoutePreviewDTO;

final readonly class PreviewWaybillRouteResult implements ServiceResultInterface
{
    public function __construct(private WaybillRoutePreviewDTO|ServiceError $result, public bool $selectionOutdated = false)
    {
    }

    public function isSuccess(): bool
    {
        return $this->result instanceof WaybillRoutePreviewDTO;
    }

    public function getBody(): ?WaybillRoutePreviewDTO
    {
        return $this->result instanceof WaybillRoutePreviewDTO ? $this->result : null;
    }

    public function getError(): ?ServiceError
    {
        return $this->result instanceof ServiceError ? $this->result : null;
    }
}
