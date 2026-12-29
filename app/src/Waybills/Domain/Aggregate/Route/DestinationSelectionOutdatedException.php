<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\Route;

use App\Shared\Infrastructure\Exception\AppException;

final class DestinationSelectionOutdatedException extends AppException
{
    public function __construct()
    {
        parent::__construct('Направление отсутствует или неоднозначно. Обновите список и выберите направления заново.');
    }
}
