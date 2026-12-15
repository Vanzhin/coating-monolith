<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Twig;

use App\Waybills\Infrastructure\Twig\WaybillSheetExtension;
use PHPUnit\Framework\TestCase;

final class WaybillSheetExtensionTest extends TestCase
{
    public function test_mileage_uses_exact_integer_arithmetic_for_server_rendering(): void
    {
        $input = [
            'initialOdometer' => '100',
            'odometerEnd' => '9007199254741193',
            'trips' => [
                ['date' => '2026-01-10', 'distance' => '9007199254740993'],
                ['date' => '2026-01-10', 'distance' => '7'],
            ],
        ];

        $mileage = $this->mileage($input);

        self::assertSame('9 007 199 254 741 000 км', $mileage['distance']);
        self::assertSame('9 007 199 254 741 193 км', $mileage['calculated']);
        self::assertSame('9 007 199 254 741 093 км', $mileage['target']);
        self::assertSame('93 км', $mileage['remaining']);
        self::assertSame('93 км', $mileage['remainingSigned']);
        self::assertFalse($mileage['remainingNegative']);
        self::assertSame('9 007 199 254 741 000 км', $mileage['dayTotals']['2026-01-10']);
    }

    public function test_mileage_is_neutral_for_invalid_distance_and_reports_overflow(): void
    {
        $input = [
            'initialOdometer' => '100',
            'odometerEnd' => '150',
            'trips' => [
                ['date' => '2026-01-10', 'distance' => '30'],
                ['date' => '2026-01-10', 'distance' => ''],
            ],
        ];

        $mileage = $this->mileage($input);

        self::assertNull($mileage['distance']);
        self::assertSame('150 км', $mileage['calculated']);
        self::assertSame('50 км', $mileage['target']);
        self::assertNull($mileage['remaining']);
        self::assertSame('—', $mileage['dayTotals']['2026-01-10']);

        $input['trips'][1]['distance'] = '70';
        $input['odometerEnd'] = '180';
        $mileage = $this->mileage($input);
        self::assertSame('+20 км', $mileage['remainingSigned']);
        self::assertTrue($mileage['remainingNegative']);
    }

    /** @param array<string, mixed> $input
     *  @return array<string, mixed> */
    private function mileage(array $input): array
    {
        $function = (new WaybillSheetExtension())->getFunctions()[0];

        return ($function->getCallable())($input);
    }
}
