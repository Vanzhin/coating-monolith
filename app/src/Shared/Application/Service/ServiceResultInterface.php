<?php

declare(strict_types=1);

namespace App\Shared\Application\Service;

/** Успех содержит тело результата, отказ — ошибку. */
interface ServiceResultInterface
{
    public function isSuccess(): bool;

    public function getBody(): ?object;

    public function getError(): ?ServiceError;
}
