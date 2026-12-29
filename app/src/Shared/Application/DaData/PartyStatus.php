<?php

declare(strict_types=1);

namespace App\Shared\Application\DaData;

enum PartyStatus: string
{
    case Active = 'ACTIVE';
    case Liquidating = 'LIQUIDATING';
    case Liquidated = 'LIQUIDATED';
    case Reorganizing = 'REORGANIZING';
    case Bankrupt = 'BANKRUPT';
}
