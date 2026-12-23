<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Audit;

/** RetryableHttpClient передаёт один и тот же объект user_data всем попыткам запроса. */
final class HttpAttemptSequence
{
    private int $number = 0;

    public function __construct(public readonly string $correlationId)
    {
    }

    public function next(): int
    {
        return ++$this->number;
    }
}
