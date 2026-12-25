<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\SuggestLocationAddresses;

use App\Shared\Application\Query\Query;

final readonly class SuggestLocationAddressesQuery extends Query
{
    public function __construct(public string $query)
    {
    }
}
