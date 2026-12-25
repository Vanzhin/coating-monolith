<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\Route;

/** Маркер отсутствующего аргумента конструктора, не значение координаты. */
enum OmittedCoordinate
{
    case Value;
}
