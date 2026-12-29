<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\SuggestLocationParties;

use App\Shared\Application\Query\Query;

final readonly class SuggestLocationPartiesQuery extends Query
{
    public function __construct(public string $query)
    {
    }
}
