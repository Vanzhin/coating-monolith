<?php

declare(strict_types=1);

namespace App\Shared\Application\DaData;

enum PartyType: string
{
    case Legal = 'LEGAL';
    case Individual = 'INDIVIDUAL';
}
