<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\Route;

/** Отсутствующий аргумент прямого вызова отличается от явно переданного null. */
enum OmittedField
{
    case Value;
}
