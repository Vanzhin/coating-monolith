<?php

declare(strict_types=1);

namespace App\Waybills\Application\UseCase\Query\GetEditableLocation;

use App\Shared\Application\Query\Query;
use Symfony\Component\Uid\Uuid;

final readonly class GetEditableLocationQuery extends Query
{
    public function __construct(public Uuid $id)
    {
    }
}
