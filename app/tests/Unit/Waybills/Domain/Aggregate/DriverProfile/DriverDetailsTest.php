<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\DriverProfile;

use App\Shared\Domain\ValueObject\FullName;
use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Domain\Aggregate\DriverProfile\DriverDetails;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DriverDetailsTest extends TestCase
{
    public function test_keeps_driver_and_license_details(): void
    {
        $issuedAt = new \DateTimeImmutable('2020-01-01');
        $details = new DriverDetails(FullName::of(' Иванов ', ' Иван '), ' 00 00 000000 ', $issuedAt, ' 000-000-000 00 ');

        self::assertSame('Иванов Иван', $details->fullName->fullString());
        self::assertSame('00 00 000000', $details->licenseNumber->formatted());
        self::assertSame($issuedAt, $details->licenseIssuedAt);
        self::assertSame('00000000000', $details->snils->value());
        self::assertSame('000-000-000 00', $details->snils->formatted());
    }

    #[DataProvider('missingDetails')]
    public function test_rejects_missing_required_text(string $license, string $snils): void
    {
        $this->expectException(AppException::class);
        new DriverDetails(FullName::of('Иванов', 'Иван'), $license, new \DateTimeImmutable('2020-01-01'), $snils);
    }

    /** @return iterable<string, array{string, string}> */
    public static function missingDetails(): iterable
    {
        yield 'license' => ['', '000-000-000 00'];
        yield 'snils' => ['00 00 000000', ' '];
    }
}
