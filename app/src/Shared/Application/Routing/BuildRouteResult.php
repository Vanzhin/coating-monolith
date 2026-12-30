<?php

declare(strict_types=1);

namespace App\Shared\Application\Routing;

use App\Shared\Application\Service\ServiceError;
use App\Shared\Application\Service\ServiceResultInterface;

final readonly class BuildRouteResult implements ServiceResultInterface
{
    public function __construct(private RouteOptions|ServiceError $result, private ?RouteError $reason = null)
    {
    }

    public function isSuccess(): bool
    {
        return $this->result instanceof RouteOptions;
    }

    public function getBody(): ?RouteOptions
    {
        return $this->result instanceof RouteOptions ? $this->result : null;
    }

    public function getError(): ?ServiceError
    {
        return $this->result instanceof ServiceError ? $this->result : null;
    }

    public function getReason(): ?RouteError
    {
        return $this->reason;
    }
}
