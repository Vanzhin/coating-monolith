<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Route;

use App\Waybills\Domain\Aggregate\Route\StreetType;
use PHPUnit\Framework\TestCase;

final class StreetTypeTest extends TestCase
{
    public function test_labels_and_abbreviations_map_to_the_same_type(): void
    {
        foreach (StreetType::cases() as $type) {
            self::assertSame($type, StreetType::fromLabel('  '.mb_strtoupper($type->label()).'  '));
            self::assertSame($type, StreetType::fromLabel(' '.mb_strtoupper($type->abbreviation()).' '));
            self::assertSame($type, StreetType::fromLabel(rtrim($type->abbreviation(), '.')));
        }
        self::assertSame(StreetType::Avenue, StreetType::fromLabel('пр-кт.'));
        self::assertSame(StreetType::Passage, StreetType::fromLabel('пр-д.'));
        self::assertSame(StreetType::Boulevard, StreetType::fromLabel('бул.'));
        self::assertNull(StreetType::fromLabel('магистраль'));
        self::assertNull(StreetType::fromLabel('тупик'));
        self::assertNull(StreetType::fromLabel(''));
    }
}
