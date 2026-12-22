<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\Route;

use App\Shared\Infrastructure\Exception\AppException;

final readonly class Street
{
    public string $name;

    public function __construct(string $name)
    {
        $name = preg_replace('/[\s\p{Z}]+/u', ' ', $name);
        $name = null === $name ? '' : trim($name);

        if (mb_strlen($name) < 2 || mb_strlen($name) > 80
            || 1 !== preg_match('/\A[\p{L}\p{M}\p{N} .\/\-\x{2010}-\x{2015}\'"«»„“”()]+\z/u', $name)
            || 1 !== preg_match('/[\p{L}\p{N}]/u', $name)
            || 1 === preg_match('/\p{L}\p{N}/u', $name)) {
            throw new AppException('Укажите корректное название улицы длиной от 2 до 80 символов.');
        }

        $this->name = $name;
    }
}
