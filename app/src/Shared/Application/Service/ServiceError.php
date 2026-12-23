<?php

declare(strict_types=1);

namespace App\Shared\Application\Service;

final readonly class ServiceError
{
    public function __construct(
        public string $message,
        public ?int $code = null,
    ) {
    }
}
